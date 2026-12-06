<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Central\Tenant;
use App\Models\Tenant\Patient;
use App\Models\User;
use App\Services\Auth\GlobalWhatsAppOtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

final class PatientAuthOtpController extends Controller
{
    public function options(GlobalWhatsAppOtpService $otpService): JsonResponse
    {
        return new JsonResponse([
            'whatsapp_otp_enabled' => $otpService->isAvailable(),
        ], Response::HTTP_OK);
    }

    public function requestOtp(Request $request, GlobalWhatsAppOtpService $otpService): JsonResponse
    {
        if (! $otpService->isAvailable()) {
            return new JsonResponse([
                'message' => 'WhatsApp OTP is not configured.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $validator = Validator::make($request->all(), [
            'cpf' => ['required', 'string'],
            'phone' => ['required', 'string'],
            'purpose' => ['required', 'string', Rule::in(['login', 'reset'])],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $cpf = preg_replace('/\D/', '', (string) $request->input('cpf'));
        $phone = $this->normalizePhone((string) $request->input('phone'));
        $purpose = (string) $request->input('purpose');

        $user = $this->findPatientUserByCpf($cpf);

        if ($user === null) {
            return new JsonResponse([
                'message' => 'No patient account with a registered phone was found for this CPF.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $registeredPhone = $this->resolveRegisteredPhone($user);

        if ($registeredPhone === '') {
            return new JsonResponse([
                'message' => 'No patient account with a registered phone was found for this CPF.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($registeredPhone !== $phone) {
            return new JsonResponse([
                'message' => 'The provided phone number does not match the registered phone.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $otpService->sendOtp($user, $cpf, $purpose);

        return new JsonResponse([
            'message' => 'Verification code sent via WhatsApp.',
        ], Response::HTTP_OK);
    }

    public function loginWithOtp(Request $request, GlobalWhatsAppOtpService $otpService): JsonResponse
    {
        if (! $otpService->isAvailable()) {
            return new JsonResponse([
                'message' => 'WhatsApp OTP is not configured.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $validator = Validator::make($request->all(), [
            'cpf' => ['required', 'string'],
            'code' => ['required', 'string', 'size:6'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $cpf = preg_replace('/\D/', '', (string) $request->input('cpf'));
        $code = (string) $request->input('code');

        $user = $otpService->verifyOtp($cpf, $code, 'login');

        if ($user === null) {
            return new JsonResponse([
                'message' => 'Invalid or expired verification code.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (! $user->is_active) {
            return new JsonResponse([
                'message' => 'Your account has been deactivated.',
            ], Response::HTTP_FORBIDDEN);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return new JsonResponse([
            'message' => 'Login successful.',
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'cpf' => $user->cpf,
                'tenant_id' => $user->tenant_id,
                'roles' => $user->getRoleNames(),
                'permissions' => $user->getAllPermissions()->pluck('name'),
            ],
        ], Response::HTTP_OK);
    }

    private function findPatientUserByCpf(string $cpf): ?User
    {
        if (strlen($cpf) !== 11) {
            return null;
        }

        return User::query()
            ->where('cpf', $cpf)
            ->orWhere('email', $cpf . '@id.domain.com')
            ->first();
    }

    private function resolveRegisteredPhone(User $user): string
    {
        $phone = $this->normalizePhone((string) ($user->phone ?? ''));

        if ($phone !== '') {
            return $phone;
        }

        if ($user->tenant_id === null) {
            return '';
        }

        $tenant = Tenant::query()->find($user->tenant_id);
        $tenantPhone = $tenant?->run(
            static fn (): ?string => Patient::query()
                ->where('user_id', $user->id)
                ->value('phone')
        );

        $normalized = $this->normalizePhone((string) ($tenantPhone ?? ''));

        if ($normalized !== '') {
            $user->update(['phone' => $normalized]);
        }

        return $normalized;
    }

    private function normalizePhone(string $phone): string
    {
        $digits = (string) preg_replace('/\D/', '', $phone);

        if ($digits === '') {
            return '';
        }

        if ((strlen($digits) === 10 || strlen($digits) === 11) && ! str_starts_with($digits, '55')) {
            return '55' . $digits;
        }

        return $digits;
    }
}
