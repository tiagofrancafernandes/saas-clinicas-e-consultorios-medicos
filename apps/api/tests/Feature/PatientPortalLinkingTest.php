<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\Central\UserRole;
use App\Enums\Tenant\WhatsAppCategory;
use App\Models\Central\Tenant;
use App\Models\Tenant\WhatsAppInstance;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PatientPortalLinkingTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        $schemas = DB::select("SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE 'tenant_%'");

        foreach ($schemas as $schema) {
            DB::statement("DROP SCHEMA IF EXISTS \"{$schema->schema_name}\" CASCADE");
        }

        parent::tearDown();
    }

    public function testPatientWithoutEmailLinksViaSyntheticCpfEmailCanLoginByCpfAndResetViaWhatsapp(): void
    {
        $superAdmin = User::factory()->create();
        $superAdmin->syncRoles([UserRole::SUPER_ADMIN->value]);
        Sanctum::actingAs($superAdmin);

        $tenant = Tenant::query()->findOrFail(
            $this->postJson('/api/central/tenants', [
                'name' => 'Clinica Portal Paciente',
                'slug' => 'clinica-portal-' . strtolower(Str::random(4)),
            ])->json('data.id')
        );

        $tenant->run(function (): void {
            WhatsAppInstance::create([
                'id' => (string) Str::uuid(),
                'label' => 'Default',
                'phone_number' => '5541984402684',
                'instance_name' => 'Tiago 2684 baileys',
                'token' => 'SECRET_TOKEN',
                'category' => WhatsAppCategory::DEFAULT,
                'is_default' => true,
                'active' => true,
            ]);
        });

        $admin = User::factory()->create(['tenant_id' => $tenant->id]);
        $admin->syncRoles([UserRole::CLINIC_ADMIN->value]);
        Sanctum::actingAs($admin);

        // 1. Create patient with CPF and no email -> creates synthetic user {cpf}@id.domain.com
        $createRes = $this->postJson('/api/tenant/patients', [
            'name' => 'Maria CPF',
            'phone' => '5541999998888',
            'tax_id' => '123.456.789-09',
        ], ['X-Tenant-ID' => $tenant->id])
            ->assertCreated();

        $patientId = (string) $createRes->json('data.id');
        $userId = (int) $createRes->json('data.user_id');
        $this->assertGreaterThan(0, $userId);

        $linkedUser = User::query()->findOrFail($userId);
        $this->assertSame('12345678909@id.domain.com', $linkedUser->email);

        // 2. Patient can request password reset via CPF -> sends OTP via WhatsApp
        $sentText = '';
        Http::fake([
            '*/message/sendText/*' => function ($request) use (&$sentText) {
                $sentText = (string) ($request->data()['text'] ?? '');

                return Http::response(['key' => ['id' => 'WA_OTP_1']], 201);
            },
        ]);

        $this->postJson('/api/auth/forgot-password', [
            'identifier' => '123.456.789-09',
            'phone' => '5541999998888',
        ])
            ->assertOk()
            ->assertJsonPath('channel', 'WHATSAPP');

        preg_match('/\*(\d{6})\*/', $sentText, $matches);
        $otpCode = $matches[1] ?? '';
        $this->assertSame(6, strlen($otpCode));

        // 3. Reset password using WhatsApp OTP code
        $this->postJson('/api/auth/reset-password-whatsapp', [
            'identifier' => '12345678909',
            'code' => $otpCode,
            'password' => 'minhasenha123',
            'password_confirmation' => 'minhasenha123',
        ])->assertOk();

        // 4. Login using CPF + password
        $this->postJson('/api/auth/login', [
            'email' => '123.456.789-09',
            'password' => 'minhasenha123',
        ])->assertOk();

        // 5. Clinic updates patient email while still synthetic -> updates user.email
        Sanctum::actingAs($admin);
        $this->putJson("/api/tenant/patients/{$patientId}", [
            'name' => 'Maria CPF',
            'phone' => '5541999998888',
            'email' => 'maria.real@example.com',
            'tax_id' => '123.456.789-09',
        ], ['X-Tenant-ID' => $tenant->id])->assertOk();

        $linkedUser->refresh();
        $this->assertSame('maria.real@example.com', $linkedUser->email);

        // 6. Clinic tries to change email again after real email is set -> user.email stays protected
        $this->putJson("/api/tenant/patients/{$patientId}", [
            'name' => 'Maria CPF',
            'phone' => '5541999998888',
            'email' => 'outro@example.com',
            'tax_id' => '123.456.789-09',
        ], ['X-Tenant-ID' => $tenant->id])->assertOk();

        $linkedUser->refresh();
        $this->assertSame('maria.real@example.com', $linkedUser->email);
        $this->assertTrue(Hash::check('minhasenha123', $linkedUser->password));

        // 7. WhatsApp OTP login flow (options -> request with phone check -> login with code)
        $this->getJson('/api/auth/patient/options')
            ->assertOk()
            ->assertJsonPath('whatsapp_otp_enabled', true);

        $this->postJson('/api/auth/patient/otp/request', [
            'cpf' => '123.456.789-09',
            'phone' => '5541999990000',
            'purpose' => 'login',
        ])->assertUnprocessable();

        $this->postJson('/api/auth/patient/otp/request', [
            'cpf' => '123.456.789-09',
            'phone' => '41999998888',
            'purpose' => 'login',
        ])->assertOk();

        preg_match('/(\d{6})/', $sentText, $loginOtpMatches);
        $loginOtpCode = $loginOtpMatches[1] ?? '';
        $this->assertSame(6, strlen($loginOtpCode));

        $this->postJson('/api/auth/patient/otp/login', [
            'cpf' => '123.456.789-09',
            'code' => '000000',
        ])->assertUnprocessable();

        $this->postJson('/api/auth/patient/otp/login', [
            'cpf' => '123.456.789-09',
            'code' => $loginOtpCode,
        ])->assertOk()->assertJsonStructure(['access_token', 'token_type', 'user']);

        // 8. Email password recovery for real email
        $this->postJson('/api/auth/forgot-password', [
            'identifier' => 'maria.real@example.com',
            'channel' => 'email',
        ])->assertOk()->assertJsonPath('channel', 'EMAIL');
    }
}
