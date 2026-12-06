<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\Central\UserRole;
use App\Enums\Tenant\AppointmentStatus;
use App\Models\Central\PatientUserLink;
use App\Models\Central\Tenant;
use App\Models\Tenant\Appointment;
use App\Models\Tenant\File;
use App\Models\Tenant\Patient;
use App\Models\Tenant\Professional;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PatientPortalMultiClinicTest extends TestCase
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

    public function testPatientWithSameEmailAcrossTwoClinicsSharesOneUserAndSeesAggregatedData(): void
    {
        $superAdmin = User::factory()->create();
        $superAdmin->syncRoles([UserRole::SUPER_ADMIN->value]);
        Sanctum::actingAs($superAdmin);

        $tenantA = Tenant::query()->findOrFail(
            $this->postJson('/api/central/tenants', [
                'name' => 'Clinica Alfa',
                'slug' => 'clinica-alfa-' . strtolower(Str::random(4)),
            ])->json('data.id')
        );

        $tenantB = Tenant::query()->findOrFail(
            $this->postJson('/api/central/tenants', [
                'name' => 'Clinica Beta',
                'slug' => 'clinica-beta-' . strtolower(Str::random(4)),
            ])->json('data.id')
        );

        $adminA = User::factory()->create(['tenant_id' => $tenantA->id]);
        $adminA->syncRoles([UserRole::CLINIC_ADMIN->value]);

        $adminB = User::factory()->create(['tenant_id' => $tenantB->id]);
        $adminB->syncRoles([UserRole::CLINIC_ADMIN->value]);

        // 1. Register patient in Clinic A (missing tax_id fails with 422)
        Sanctum::actingAs($adminA);
        $this->postJson('/api/tenant/patients', [
            'name' => 'Maria Global',
            'phone' => '5541999990000',
            'email' => 'maria.global@example.com',
        ], ['X-Tenant-ID' => $tenantA->id])->assertUnprocessable();

        $patientARes = $this->postJson('/api/tenant/patients', [
            'name' => 'Maria Global',
            'tax_id' => '529.982.247-25',
            'phone' => '5541999990000',
            'email' => 'maria.global@example.com',
        ], ['X-Tenant-ID' => $tenantA->id])->assertCreated();
        $patientAId = (string) $patientARes->json('data.id');

        // 2. Register same CPF in Clinic B (without email) -> reuses the same User without duplicating
        Sanctum::actingAs($adminB);
        $patientBRes = $this->postJson('/api/tenant/patients', [
            'name' => 'Maria Global',
            'tax_id' => '52998224725',
            'phone' => '5541999990000',
        ], ['X-Tenant-ID' => $tenantB->id])->assertCreated();
        $patientBId = (string) $patientBRes->json('data.id');

        $this->assertSame(1, User::query()->where('cpf', '52998224725')->count());
        $patientUser = User::query()->where('cpf', '52998224725')->firstOrFail();
        $this->assertSame(2, PatientUserLink::query()->where('user_id', $patientUser->id)->count());

        // Seed 1 appointment + 1 file in Clinic A, and 1 appointment in Clinic B
        $tenantA->run(function () use ($patientAId): void {
            $prof = Professional::create([
                'id' => (string) Str::uuid(),
                'name' => 'Dr. Alfa',
                'specialty' => 'Cardiologia',
                'license_number' => 'CRM-A1',
                'is_active' => true,
            ]);
            Appointment::create([
                'id' => (string) Str::uuid(),
                'professional_id' => $prof->id,
                'patient_id' => $patientAId,
                'start_time_utc' => CarbonImmutable::now('UTC')->addDay(),
                'end_time_utc' => CarbonImmutable::now('UTC')->addDay()->addMinutes(30),
                'status' => AppointmentStatus::SCHEDULED,
                'price_in_cents' => 10000,
                'payment_status' => 'PENDING',
                'origin_timezone' => 'America/Sao_Paulo',
            ]);
            File::create([
                'id' => (string) Str::uuid(),
                'fileable_type' => Patient::class,
                'fileable_id' => $patientAId,
                'collection' => 'exams',
                'visibility' => 'SHARED_TEAM',
                'disk' => 'local',
                'file_path' => 'patients/exame_alfa.pdf',
                'original_filename' => 'exame_alfa.pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => 1024,
            ]);
        });

        $tenantB->run(function () use ($patientBId): void {
            $prof = Professional::create([
                'id' => (string) Str::uuid(),
                'name' => 'Dra. Beta',
                'specialty' => 'Dermatologia',
                'license_number' => 'CRM-B1',
                'is_active' => true,
            ]);
            Appointment::create([
                'id' => (string) Str::uuid(),
                'professional_id' => $prof->id,
                'patient_id' => $patientBId,
                'start_time_utc' => CarbonImmutable::now('UTC')->addDays(2),
                'end_time_utc' => CarbonImmutable::now('UTC')->addDays(2)->addMinutes(30),
                'status' => AppointmentStatus::CONFIRMED,
                'price_in_cents' => 15000,
                'payment_status' => 'PENDING',
                'origin_timezone' => 'America/Sao_Paulo',
            ]);
        });

        // 3. Patient logs in once and sees both clinics, both appointments, and documents
        Sanctum::actingAs($patientUser);

        $this->getJson('/api/patient/clinics')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/patient/appointments')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/patient/documents')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.clinic_name', 'Clinica Alfa')
            ->assertJsonPath('data.0.original_filename', 'exame_alfa.pdf');
    }
}
