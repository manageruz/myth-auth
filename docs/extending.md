# Extending

## Core classes

`Authentication` and `Authorization` have their own interfaces and configurations. See the
appropriate docs for each component:
* [Authentication](authentication.md)
* [Authorization](authorization.md)

## Database

This library is intentionally slim on user identifying information, having only the fields necessary for
authentication and authorization. You will likely want to add fields like a user's name or phone number,
which you can do by creating your own migration with these fields.

## Models

The library loads its models with CodeIgniter's `model()` function, so you can replace them with your own. Your model must
extend the original one. A model in **app/Models/** is **not** picked up by its name alone: CodeIgniter only does that for
short class names, and the library uses full ones. Register your model in the `pre_system` event in
**app/Config/Events.php**:

```php
use CodeIgniter\Config\Factories;
use CodeIgniter\Events\Events;

Events::on('pre_system', static function (): void {
    Factories::define('models', \Myth\Auth\Models\UserModel::class, \App\Models\UserModel::class);
});
```

This must happen before the original model is loaded for the first time. The commands `auth:set_password` and
`auth:activate_user` always use the original `UserModel`.

Using `auth:publish` is a good starting point for providing these overriding models. Published models have to be registered
in the same way.

To replace the model of one service only, pass yours to `setUserModel()` or `setLoginModel()`, for example
`service('authentication')->setUserModel($model)`.

Similarly, extending the models allows you to provide a new return type and make use of new
Entities with your own casts and class methods.

If you extend the Model and supply your own validation rules you can also enforce those on the
`AuthController` by providing a `$registrationRules` property in **app/Config/Validation.php**. It replaces the
default rules for `username` and `email`; the password rules always apply.

### Alternate Models

Since version `1.2.0` this library includes an alternate version of the authorization models
that use specific Entities as their return types. These models are not yet used by the library
itself for backwards-compatibility, but they are highly recommended for any implementing
projects or model extensions.

* `Myth\Auth\Models\GroupModel` returns `Myth\Auth\Entities\Group`
* `Myth\Auth\Models\PermissionModel` returns `Myth\Auth\Entities\Permission`

## Views

Myth:Auth uses its own views by default, but you may want to update these in order to change
the appearance or add form fields. Create your own **app/Config/Auth.php** as an extension
of the package's version and add a `$views` property as an array of "method => view path".
Here are the default values:

```php
	public $views = [
		'login'		      => 'Myth\Auth\Views\login',
		'register'		  => 'Myth\Auth\Views\register',
		'forgot'		  => 'Myth\Auth\Views\forgot',
		'reset'		      => 'Myth\Auth\Views\reset',
		'emailForgot'	  => 'Myth\Auth\Views\emails\forgot',
		'emailActivation' => 'Myth\Auth\Views\emails\activation',
	];
```

Every view is wrapped in Myth:Auth's default layout, which can also be changed by modifying
the `$viewLayout` property in the same config file:

```php
	public $viewLayout = 'Myth\Auth\Views\layout';
```

## Example

You are developing a web app and need to track users' names and phone numbers in addition
to the regular fields used for authentication. First step is to modify the database to
add these fields, so you create **app/Database/Migrations/20190603101528_alter_table_users.php**
and define `firstname`, `lastname`, and `phone`
(see [an example migration](../examples/20190603101528_alter_table_users.php)).

Next you need to let the `UserModel` know about these additional fields. Second step is to create
**app/Models/UserModel.php** and update the list of allowed fields to include the new fields:

```php
<?php namespace App\Models;

use Myth\Auth\Models\UserModel as MythModel;

class UserModel extends MythModel
{
    protected $allowedFields = [
        'email', 'username', 'password_hash', 'reset_hash', 'reset_at', 'reset_expires', 'activate_hash',
        'status', 'status_message', 'active', 'force_pass_reset', 'permissions', 'deleted_at',
        'firstname', 'lastname', 'phone',
    ];
}
```

> **Notice** The new model extends Myth's version, so all the other necessary properties and methods are still available.

Register the new model in **app/Config/Events.php**, as shown in [Models](#models), so that Myth:Auth uses it.

Next, you would like to add a shorthand for displaying a user's full name, with a
default name in case a user has not supplied one yet. We will need a new Entity for this,
so create **app/Entities/User.php**:

```php
<?php namespace App\Entities;

use Myth\Auth\Entities\User as MythUser;

class User extends MythUser
{
    /**
     * Returns a full name: "first last"
     */
    public function getName(): string
    {
        $name = trim(($this->attributes['firstname'] ?? '') . ' ' . ($this->attributes['lastname'] ?? ''));

        return $name === '' ? 'Guest User' : $name;
    }
}
```

> **Notice** We use the Entity method naming convention "getXxxx()" so our method is accessible as a magic property: `echo $user->name;`

Now that we have our new entity, we need to update our `UserModel` to return it instead of the
default Myth:Auth version:

```php
class UserModel extends MythModel
{
    protected $returnType = 'App\Entities\User';
	...
```

Next, we want to collect phone numbers during the initial registration. In order to do this
we will need our own View, so create **app/Views/register.php** (probably as a copy of
[the original](../src/Views/register.php)) and add your new field:

```php
	<div class="form-group">
		<label for="phone">Phone number</label>
		<input type="tel" class="form-control <?= session('errors.phone') ? 'is-invalid' : '' ?>" name="phone" placeholder="Phone number" value="<?= old('phone') ?>">
	</div>
```

Finally, tell Myth:Auth about the view and the field in **app/Config/Auth.php**:

```php
<?php namespace Config;

class Auth extends \Myth\Auth\Config\Auth
{
    public $views = [
        'login'           => 'Myth\Auth\Views\login',
        'register'        => 'register',
        'forgot'          => 'Myth\Auth\Views\forgot',
        'reset'           => 'Myth\Auth\Views\reset',
        'emailForgot'     => 'Myth\Auth\Views\emails\forgot',
        'emailActivation' => 'Myth\Auth\Views\emails\activation',
    ];

    public $personalFields = ['phone'];
}
```

For security, the registration only saves the password and the fields listed in `$validFields` and `$personalFields`. Any
other form value is ignored. Passwords that contain a value from `$personalFields` are rejected by the
`NothingPersonalValidator`.
