<?php

declare(strict_types=1);

namespace Modules\Identity\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Identity\Enums\Role;
use Modules\Identity\Rules\PasswordPolicy;

/**
 * Create a verified admin / support agent, or promote an existing account, without hand-written SQL.
 *
 *   php artisan identity:make-staff boss@example.com --role=admin            (asks for the password)
 *   php artisan identity:make-staff agent@example.com --role=support_agent
 *
 * New accounts must satisfy the normal password policy. An existing account keeps its password; only its role
 * (and verification) change. Every run writes an `audit` log line with ids only (never the e-mail or password).
 */
final class MakeStaffUser extends Command
{
    protected $signature = 'identity:make-staff
        {email : Account e-mail address}
        {--role=admin : admin or support_agent}
        {--name= : Display name of a NEW account (default: the part before the @)}
        {--password= : Password of a NEW account (prefer the prompt: arguments end up in the shell history)}';

    protected $description = 'Create a verified admin or support agent, or promote an existing account (audit logged).';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $role = (string) $this->option('role');
        if (! in_array($role, [Role::Admin->value, Role::SupportAgent->value], true)) {
            $this->error('--role must be admin or support_agent.');

            return self::FAILURE;
        }
        if (Validator::make(['email' => $email], ['email' => ['required', 'email:rfc', 'max:254']])->fails()) {
            $this->error('The e-mail address is not valid.');

            return self::FAILURE;
        }

        $now = now();
        $existing = DB::table('users')->whereRaw('lower(email) = ?', [$email])->first(['id', 'role']);
        if ($existing !== null) {
            DB::table('users')->where('id', $existing->id)->update(['role' => $role, 'updated_at' => $now]);
            DB::table('users')->where('id', $existing->id)->whereNull('email_verified_at')->update(['email_verified_at' => $now]);
            Log::channel('audit')->info('staff_account_provisioned', [
                'user_id' => (string) $existing->id, 'role' => $role, 'previous_role' => (string) $existing->role, 'created' => false,
            ]);
            $this->info("Promoted the existing account {$email} to {$role} (password unchanged).");

            return self::SUCCESS;
        }

        $password = (string) $this->option('password');
        if ($password === '') {
            if (! $this->input->isInteractive()) {
                $this->error('No password given and no terminal to ask for one: pass --password or run interactively.');

                return self::FAILURE;
            }
            $password = (string) $this->secret('Password (at least 12 characters)');
            if ($password !== (string) $this->secret('Repeat the password')) {
                $this->error('The passwords do not match.');

                return self::FAILURE;
            }
        }
        $check = Validator::make(['password' => $password], ['password' => ['required', 'string', new PasswordPolicy($email)]]);
        if ($check->fails()) {
            foreach ($check->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $name = trim((string) $this->option('name'));
        $name = mb_substr($name === '' ? Str::before($email, '@') : $name, 0, 100);
        $id = (string) Str::uuid7();
        DB::table('users')->insert([
            'id' => $id, 'name' => $name, 'email' => $email, 'email_verified_at' => $now, 'password' => Hash::make($password),
            'role' => $role, 'failed_login_count' => 0, 'locked_until' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        Log::channel('audit')->info('staff_account_provisioned', ['user_id' => $id, 'role' => $role, 'previous_role' => null, 'created' => true]);
        $this->info("Created {$role} account {$email} (verified).");

        return self::SUCCESS;
    }
}
