<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Tenant\WhatsAppCategory;
use App\Models\Central\Tenant;
use App\Models\Tenant\Patient;
use App\Models\User;
use App\Services\Auth\GlobalWhatsAppOtpService;
use App\Services\Messaging\WhatsAppDriver;
use App\Services\Patient\PatientUserLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Symfony\Component\HttpFoundation\Response;

final class PatientPasswordResetController
{
    public function forgotPassword(Request $request, WhatsAppDriver $driver, GlobalWhatsAppOtpService $otpService): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:32'],
            'channel' => ['nullable', 'string', 'in:email,whatsapp'],
        ]);

        $identifier = trim($validated['identifier']);

        if (! str_contains($identifier, '@')) {
            $digits = (string) preg_replace('/\D+/', '', $identifier);

            if (strlen($digits) === 11) {
                $identifier = "{$digits}@" . PatientUserLinkService::SYNTHETIC_DOMAIN;
            }
        }

        $user = User::query()->where('email', strtolower($identifier))->first();

        if ($user === null) {
            return new JsonResponse([
                'message' => 'If an account matches that identifier, recovery instructions have been sent.',
            ], Response::HTTP_OK);
        }

        $useWhatsapp = ($validated['channel'] ?? null) === 'whatsapp'
            || str_ends_with($user->email, '@' . PatientUserLinkService::SYNTHETIC_DOMAIN);

        if ($useWhatsapp) {
            if (! $otpService->isAvailable()) {
                return new JsonResponse([
                    'message' => 'WhatsApp recovery is not configured.',
                ], Response::HTTP_SERVICE_UNAVAILABLE);
            }

            $providedPhone = preg_replace('/\D+/', '', (string) ($validated['phone'] ?? ''));

            if ((strlen($providedPhone) === 10 || strlen($providedPhone) === 11) && ! str_starts_with($providedPhone, '55')) {
                $providedPhone = '55' . $providedPhone;
            }

            $registeredPhone = preg_replace('/\D+/', '', (string) ($user->phone ?? ''));

            if ((strlen($registeredPhone) === 10 || strlen($registeredPhone) === 11) && ! str_starts_with($registeredPhone, '55')) {
                $registeredPhone = '55' . $registeredPhone;
            }

            if ($registeredPhone === '') {
                $tenant = Tenant::query()->find($user->tenant_id);
                $tenantPhone = $tenant?->run(
                    static fn (): ?string => Patient::query()
                        ->where('user_id', $user->id)
                        ->value('phone')
                );
                $registeredPhone = preg_replace('/\D+/', '', (string) ($tenantPhone ?? ''));
            }

            if ($providedPhone === '' || $registeredPhone === '' || $providedPhone !== $registeredPhone) {
                return new JsonResponse([
                    'message' => 'The provided phone number does not match the registered phone.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            Cache::put("pwd_reset_otp:{$user->id}", Hash::make($code), now()->addMinutes(10));

            $driver->send($registeredPhone, 'direct_message', [
                'category' => WhatsAppCategory::DEFAULT->value,
                'text' => "Seu código de recuperação de senha é: *{$code}*. Válido por 10 minutos.",
            ]);

            return new JsonResponse([
                'message' => 'If an account matches that identifier, a recovery code was sent via WhatsApp.',
                'channel' => 'WHATSAPP',
            ], Response::HTTP_OK);
        }

        $token = Password::broker()->createToken($user);
        $user->sendPasswordResetNotification($token);

        return new JsonResponse([
            'message' => 'Password reset email sent successfully.',
            'channel' => 'EMAIL',
        ], Response::HTTP_OK);
    }

    public function resetWithWhatsAppCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:150'],
            'code' => ['required', 'string', 'size:6'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);

        $identifier = trim($validated['identifier']);

        if (! str_contains($identifier, '@')) {
            $digits = (string) preg_replace('/\D+/', '', $identifier);

            if (strlen($digits) === 11) {
                $identifier = "{$digits}@" . PatientUserLinkService::SYNTHETIC_DOMAIN;
            }
        }

        $user = User::query()->where('email', strtolower($identifier))->first();

        if ($user === null) {
            return new JsonResponse(['message' => 'Invalid recovery code.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $hashedCode = Cache::get("pwd_reset_otp:{$user->id}");

        if (! is_string($hashedCode) || ! Hash::check($validated['code'], $hashedCode)) {
            return new JsonResponse(['message' => 'Invalid or expired recovery code.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user->update(['password' => $validated['password']]);
        Cache::forget("pwd_reset_otp:{$user->id}");

        return new JsonResponse([
            'message' => 'Password updated successfully.',
        ], Response::HTTP_OK);
    }
}
