<?php

declare(strict_types=1);

namespace App\Services\Patient;

use App\Enums\Central\UserRole;
use App\Models\Central\PatientUserLink;
use App\Models\Tenant\Patient;
use App\Models\User;
use App\Rules\ValidCpf;
use Illuminate\Support\Str;

final class PatientUserLinker
{
    public static function link(Patient $patient, string $tenantId, string $defaultPassword = 'password'): ?User
    {
        $normalizedCpf = ValidCpf::normalize($patient->tax_id);

        if ($normalizedCpf === '' && ! $patient->email) {
            return null;
        }

        $user = null;

        if ($normalizedCpf !== '') {
            $user = User::query()->where('cpf', $normalizedCpf)->first();
        }

        if ($user === null && $patient->email) {
            $user = User::query()->where('email', $patient->email)->first();

            if ($user !== null && $normalizedCpf !== '' && ! $user->cpf) {
                $user->forceFill(['cpf' => $normalizedCpf])->save();
            }
        }

        if ($user === null) {
            $user = User::create([
                'name' => $patient->name,
                'email' => $patient->email,
                'cpf' => $normalizedCpf !== '' ? $normalizedCpf : null,
                'password' => $defaultPassword,
                'tenant_id' => $tenantId,
                'is_active' => true,
                'email_verified_at' => $patient->email ? now() : null,
            ]);
            $user->syncRoles([UserRole::PATIENT->value]);
        }

        PatientUserLink::query()->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'patient_id' => $patient->id,
            ],
            [
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
            ]
        );

        return $user;
    }
}
