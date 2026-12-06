<?php

declare(strict_types=1);

namespace App\Services\Patient;

use App\Enums\Central\UserRole;
use App\Models\Tenant\Patient;
use App\Models\User;
use Illuminate\Support\Str;

final class PatientUserLinkService
{
    public const string SYNTHETIC_DOMAIN = 'id.domain.com';

    public function linkOrCreateForPatient(Patient $patient, string $tenantId): ?User
    {
        if ($patient->user_id !== null) {
            $existing = User::query()->find($patient->user_id);

            if ($existing !== null) {
                return $existing;
            }
        }

        $resolvedEmail = $this->resolveLoginEmail($patient);

        if ($resolvedEmail === null) {
            return null;
        }

        $cpfDigits = preg_replace('/\D/', '', (string) $patient->tax_id);
        $user = User::query()
            ->where('email', $resolvedEmail)
            ->when(strlen($cpfDigits) === 11, fn ($query) => $query->orWhere('cpf', $cpfDigits))
            ->first();

        if ($user === null) {
            $phoneDigits = preg_replace('/\D/', '', (string) $patient->phone);

            $user = User::create([
                'name' => $patient->name,
                'email' => $resolvedEmail,
                'cpf' => strlen($cpfDigits) === 11 ? $cpfDigits : null,
                'phone' => $phoneDigits !== '' ? $phoneDigits : null,
                'password' => Str::random(24),
                'tenant_id' => $tenantId,
                'is_active' => true,
                'email_verified_at' => now(),
            ]);
            $user->syncRoles([UserRole::PATIENT->value]);
        } elseif ($user->email === null || $user->email === '') {
            $user->update(['email' => $resolvedEmail]);
        }

        if ($patient->user_id !== $user->id) {
            $patient->update(['user_id' => $user->id]);
        }

        return $user;
    }

    public function syncEmailFromClinic(Patient $patient, ?string $newEmail): void
    {
        if ($patient->user_id === null || $newEmail === null || trim($newEmail) === '') {
            return;
        }

        $user = User::query()->find($patient->user_id);

        if ($user === null) {
            return;
        }

        // Only allow clinic to replace synthetic @id.domain.com email; never overwrite a real patient email
        if (! str_ends_with($user->email, '@' . self::SYNTHETIC_DOMAIN)) {
            return;
        }

        $normalized = strtolower(trim($newEmail));
        $emailTaken = User::query()
            ->where('email', $normalized)
            ->where('id', '!=', $user->id)
            ->exists();

        if (! $emailTaken) {
            $user->update(['email' => $normalized]);
        }
    }

    public function syncPhoneFromClinic(Patient $patient, ?string $newPhone): void
    {
        if ($patient->user_id === null || $newPhone === null || trim($newPhone) === '') {
            return;
        }

        $user = User::query()->find($patient->user_id);

        if ($user === null) {
            return;
        }

        $normalized = (string) preg_replace('/\D/', '', $newPhone);

        if ((strlen($normalized) === 10 || strlen($normalized) === 11) && ! str_starts_with($normalized, '55')) {
            $normalized = '55' . $normalized;
        }

        if ($normalized !== '' && $user->phone !== $normalized) {
            $user->update(['phone' => $normalized]);
        }
    }

    private function resolveLoginEmail(Patient $patient): ?string
    {
        if ($patient->email !== null && trim($patient->email) !== '') {
            return strtolower(trim($patient->email));
        }

        $cpfDigits = (string) preg_replace('/\D+/', '', (string) $patient->tax_id);

        if (strlen($cpfDigits) === 11) {
            return "{$cpfDigits}@" . self::SYNTHETIC_DOMAIN;
        }

        return null;
    }
}
