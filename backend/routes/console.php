<?php

use App\Models\User;
use App\Rules\ValidPasswordBytes;
use App\Services\CansiHouseMenuUpdate;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('menu:update-cansi-house {username}', function (string $username) {
    $actor = User::where('username', $username)->firstOrFail();
    $isAdmin = DB::table('role_user')->join('roles', 'roles.id', '=', 'role_user.role_id')
        ->where('role_user.user_id', $actor->id)->where('roles.name', 'admin')->exists();
    if (! $isAdmin) {
        $this->error('The audit actor must be an administrator.');
        return 1;
    }
    app(CansiHouseMenuUpdate::class)->apply($actor);
    $this->info('Menu updated. Review the two unassigned chicken meal codes.');
    return 0;
})->purpose('Apply the selected Cansi House menu update with an administrator audit actor');

Artisan::command('app:create-admin', function () {
    if (! $this->input->isInteractive()) {
        $this->error('Administrator creation requires an interactive terminal.');

        return 1;
    }

    $role = DB::table('roles')->where('name', 'admin')->first();
    if (! $role) {
        $this->error('The admin role is missing. Run php artisan db:seed first.');

        return 1;
    }

    $username = $this->ask('Administrator username', 'admin');
    $email = $this->ask('Administrator email');
    $password = $this->secret('Administrator password (at least 12 characters)', false);
    $confirmation = $this->secret('Confirm administrator password', false);

    $validator = Validator::make([
        'username' => $username,
        'email' => $email,
        'password' => $password,
        'password_confirmation' => $confirmation,
    ], [
        'username' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_.-]+$/', 'unique:users,username'],
        'email' => ['required', 'email', 'max:255', 'unique:users,email'],
        'password' => ['required', 'string', 'min:12', 'confirmed', new ValidPasswordBytes],
    ]);

    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $error) {
            $this->error($error);
        }

        return 1;
    }

    DB::transaction(function () use ($username, $email, $password, $role) {
        $user = User::create([
            'name' => $username,
            'username' => $username,
            'email' => $email,
            'password' => Hash::make($password),
        ]);
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => $role->id]);
    });

    $this->info('Administrator created. Staff login and permissions are not implemented yet.');

    return 0;
})->purpose('Create an administrator using an interactive password prompt');
