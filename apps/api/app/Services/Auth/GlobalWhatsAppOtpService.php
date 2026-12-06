<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\Tenant\WhatsAppCategory;
use App\Models\User;
use App\Services\Messaging\WhatsAppDriver;
use Illuminate\Support\Facades\Cache;

final class GlobalWhatsAppOtpService
{
    private const OTP_TTL_MINUTES = 10;

    public function __construct(
        private readonly WhatsAppDriver $driver,
    ) {
    }

    public function isAvailable(): bool
    {
        $enabled = (bool) config('services.evolution_api.global.enabled', false);
        $baseUrl = trim((string) config('services.evolution_api.global.base_url', ''));
        $instance = trim((string) config('services.evolution_api.global.instance_name', ''));
        $apiKey = trim((string) config('services.evolution_api.global.api_key', ''));

        return $enabled && $baseUrl !== '' && $instance !== '' && $apiKey !== '';
    }

    public function sendOtp(User $user, string $cpf, string $purpose): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $cacheKey = $this->cacheKey($cpf, $purpose);

        Cache::put($cacheKey, [
            'code' => $code,
            'user_id' => $user->id,
        ], now()->addMinutes(self::OTP_TTL_MINUTES));

        $actionLabel = $purpose === 'login' ? 'entrar no Portal do Paciente' : 'redefinir sua senha';
        $message = "Seu codigo de verificacao para {$actionLabel} e: {$code}. Valido por 10 minutos.";

        $this->driver->send(
            (string) $user->phone,
            'direct_message',
            [
                'category' => WhatsAppCategory::DEFAULT->value,
                'text' => $message,
            ]
        );
    }

    public function verifyOtp(string $cpf, string $code, string $purpose): ?User
    {
        $cacheKey = $this->cacheKey($cpf, $purpose);
        $cached = Cache::get($cacheKey);

        if (! is_array($cached) || ($cached['code'] ?? null) !== $code) {
            return null;
        }

        Cache::forget($cacheKey);

        return User::query()->find($cached['user_id'] ?? null);
    }

    private function cacheKey(string $cpf, string $purpose): string
    {
        return "patient_whatsapp_otp:{$purpose}:{$cpf}";
    }
}
