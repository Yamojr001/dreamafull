<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Message;
use App\Models\RuleVersion;
use App\Models\User;
use App\Services\RuleRepository;
use App\Services\TotpVerifier;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

final class DreamaSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['super_admin', 'admin', 'clinician', 'analyst', 'support', 'doctor'] as $roleName) {
            Role::query()->firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }

        $repo = app(RuleRepository::class);
        $rulesPath = $repo->contractsDir() . '/rules/drid-2.0.0.json';
        if (is_file($rulesPath)) {
            /** @var array<string, mixed> $rules */
            $rules = json_decode((string) file_get_contents($rulesPath), true, 512, JSON_THROW_ON_ERROR);
            RuleVersion::query()->updateOrCreate(
                ['version' => (string) $rules['version']],
                [
                    'status' => 'live',
                    'rules' => $rules,
                    'published_at' => now(),
                ],
            );
        }

        // Seed EN & HA clinical messages from dreama-contracts/i18n/
        foreach (['en', 'ha'] as $lang) {
            $path = $repo->contractsDir() . "/i18n/{$lang}.json";
            if (!is_file($path)) {
                continue;
            }
            /** @var array<string, mixed> $catalog */
            $catalog = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            foreach (['next_steps' => 'next_step', 'alerts' => 'alert', 'reasons' => 'reason'] as $group => $tierOrAlert) {
                foreach ((array) ($catalog[$group] ?? []) as $key => $body) {
                    if (!is_string($body)) {
                        continue;
                    }
                    Message::query()->updateOrCreate(
                        ['key' => "{$group}.{$key}", 'language' => $lang],
                        [
                            'tier_or_alert' => $tierOrAlert,
                            'body' => $body,
                            'status' => 'live',
                        ],
                    );
                }
            }
        }

        // Seed dev staff accounts with TOTP secrets enabled (local/testing convenience)
        if (app()->environment('local', 'testing')) {
            $staff = [
                ['email' => 'superadmin@dreama.ng', 'name' => 'Ngozi Okafor', 'role' => 'super_admin'],
                ['email' => 'clinician@dreama.ng', 'name' => 'Dr. Yusuf Ibrahim', 'role' => 'clinician'],
                ['email' => 'analyst@dreama.ng', 'name' => 'Sadiq Abdullahi', 'role' => 'analyst'],
                ['email' => 'support@dreama.ng', 'name' => 'Zainab Musa', 'role' => 'support'],
            ];

            foreach ($staff as $s) {
                $user = User::query()->firstOrCreate(
                    ['email' => $s['email']],
                    [
                        'name' => $s['name'],
                        'password' => Hash::make('DreamaStaff#2026!'),
                        'language' => 'en',
                        'status' => 'active',
                        'two_factor_secret' => TotpVerifier::generateSecret(),
                        'two_factor_recovery_codes' => ['BACKUP-0001', 'BACKUP-0002'],
                        'two_factor_confirmed_at' => now(),
                    ],
                );
                $user->syncRoles([$s['role']]);
            }

            // Seed a dev verified external Doctor account for Doctor Portal testing
            $docUser = User::query()->firstOrCreate(
                ['email' => 'doctor@dreama.ng'],
                [
                    'name' => 'Dr. Amina Bello',
                    'username' => 'dr_amina',
                    'password' => Hash::make('DreamaDoc#2026!'),
                    'language' => 'en',
                    'gender' => 'female',
                    'status' => 'active',
                ],
            );
            $docUser->syncRoles(['doctor']);
            \App\Models\Doctor::query()->firstOrCreate(
                ['user_id' => $docUser->id],
                [
                    'registration_number' => 'MDCN/2026/00412',
                    'clinic' => 'Aminu Kano Teaching Hospital',
                    'status' => 'verified',
                    'verified_at' => now(),
                ],
            );
        }
    }
}
