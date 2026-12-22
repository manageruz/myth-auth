<?php

use CodeIgniter\CodeIgniter;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\ControllerTestTrait;
use Config\Services;
use Config\Validation;
use Myth\Auth\Authentication\Activators\EmailActivator;
use Myth\Auth\Authentication\Passwords\PasswordValidator;
use Myth\Auth\Authentication\Passwords\ValidationRules;
use Myth\Auth\Config\Auth as AuthConfig;
use Myth\Auth\Controllers\AuthController;
use Myth\Auth\Entities\User;
use Myth\Auth\Models\UserModel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Support\AuthTestCase;

/**
 * Reproduction only, not to be merged.
 *
 * Puts real files into the application folder (app/Config/Auth.php and
 * app/Models/UserModel.php), as an application would, and records what
 * the library gets from CodeIgniter.
 *
 * The tests named "BUG" describe the current, wrong behaviour: when they
 * pass, the bug is reproduced. The tests named "Control" show that the
 * application files themselves are found and valid.
 *
 * Every test runs in its own process, because a class cannot be
 * unloaded once PHP has seen it.
 *
 * @internal
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AppOverridesTest extends AuthTestCase
{
    use ControllerTestTrait;

    /**
     * 11 characters: enough for the library (8), not for the application (40).
     */
    private const PASSWORD = 'xaH96AhjglK';

    private const APP_CONFIG = <<<'PHP'
        <?php

        namespace Config;

        class Auth extends \Myth\Auth\Config\Auth
        {
            public $minimumPasswordLength = 40;
            public $requireActivation;
            public $reservedRoutes = [
                'login'                   => 'signin',
                'logout'                  => 'logout',
                'register'                => 'register',
                'activate-account'        => 'activate-account',
                'resend-activate-account' => 'resend-activate-account',
                'forgot'                  => 'forgot',
                'reset-password'          => 'reset-password',
            ];
        }
        PHP;

    private const APP_MODEL = <<<'PHP'
        <?php

        namespace App\Models;

        class UserModel extends \Myth\Auth\Models\UserModel
        {
        }
        PHP;

    /**
     * @var list<string>
     */
    private array $created = [];

    protected function setUp(): void
    {
        $this->createAppFile('Config/Auth.php', self::APP_CONFIG);
        $this->createAppFile('Models/UserModel.php', self::APP_MODEL);

        Services::reset();

        parent::setUp();

        // Forget everything that was looked up before the files existed.
        Factories::reset();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->created as $file) {
            unlink($file);
        }
    }

    public function testControlRunsOnCodeIgniter47(): void
    {
        $this->assertTrue(version_compare(CodeIgniter::CI_VERSION, '4.7.0', '>='), CodeIgniter::CI_VERSION);
    }

    public function testControlShortNameFindsAppConfig(): void
    {
        $this->assertSame('Config\Auth', $this->className(config('Auth')));
        $this->assertSame(40, config('Auth')->minimumPasswordLength);
    }

    public function testControlAppConfigRejectsTheShortPassword(): void
    {
        $validator = new PasswordValidator(config('Auth'));

        $this->assertFalse($validator->check(self::PASSWORD, $this->visitor()));
    }

    public function testControlDefineReplacesTheModel(): void
    {
        Factories::define('models', UserModel::class, 'App\Models\UserModel');

        $this->assertSame('App\Models\UserModel', $this->className(model(UserModel::class)));
    }

    public function testBugFullNameIgnoresAppConfig(): void
    {
        $this->assertSame('Myth\Auth\Config\Auth', $this->className(config(AuthConfig::class)));
        $this->assertSame(8, config(AuthConfig::class)->minimumPasswordLength);
    }

    public function testBugFullNameIgnoresAppModel(): void
    {
        $this->assertSame('Myth\Auth\Models\UserModel', $this->className(model(UserModel::class)));
    }

    public function testBugPasswordsServiceIgnoresAppMinimumLength(): void
    {
        $this->assertTrue(Services::passwords(null, false)->check(self::PASSWORD, $this->visitor()));
    }

    public function testBugActivatorServiceIgnoresAppSetting(): void
    {
        // The application turned activation off, so this should not be EmailActivator.
        $this->assertSame(EmailActivator::class, $this->className(Services::activator(null, false)));
    }

    public function testBugRoutesIgnoreAppReservedRoutes(): void
    {
        $routes = Services::routes(false);
        $routes->loadRoutes();

        // The application asked for "signin".
        $this->assertSame('/login', $routes->reverseRoute('login'));
    }

    public function testBugRegistrationAcceptsTooShortPassword(): void
    {
        $validation             = new Validation();
        $validation->ruleSets[] = ValidationRules::class;
        $validation->ruleSets   = array_reverse($validation->ruleSets);
        Factories::injectMock('Config', 'Validation', $validation);

        $routes = service('routes');
        $routes->add('signin', 'AuthController::login', ['as' => 'login']);
        $routes->add('register', 'AuthController::register', ['as' => 'register']);
        Services::injectMock('routes', $routes);

        $_SESSION = [];

        $data = [
            'username'     => 'Joe Cool',
            'email'        => 'jc@example.com',
            'password'     => self::PASSWORD,
            'pass_confirm' => self::PASSWORD,
        ];

        $request = service('request', null, false);
        $this->setPrivateProperty($request, 'globals', ['request' => $data, 'post' => $data]);

        $result = $this->withUri(site_url('register'))
            ->withRequest($request)
            ->controller(AuthController::class)
            ->execute('attemptRegister');

        $this->assertTrue($result->isRedirect());
        $this->assertSame(lang('Auth.registerSuccess'), $_SESSION['message'] ?? null);
        $this->seeInDatabase('users', ['email' => $data['email']]);
    }

    private function createAppFile(string $path, string $content): void
    {
        $file = APPPATH . $path;

        if (is_file($file)) {
            $this->fail($file . ' already exists.');
        }

        file_put_contents($file, $content . "\n");
        $this->created[] = $file;
    }

    private function className(?object $object): string
    {
        return $object === null ? 'null' : $object::class;
    }

    private function visitor(): User
    {
        return new User([
            'username' => 'Joe Cool',
            'email'    => 'jc@example.com',
        ]);
    }
}
