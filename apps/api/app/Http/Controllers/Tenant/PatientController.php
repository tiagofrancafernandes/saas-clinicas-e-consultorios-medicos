<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Enums\Central\PermissionName;
use App\Models\Tenant\MedicalRecord;
use App\Models\Tenant\Patient;
use App\Models\User;
use App\Rules\ValidCpf;
use App\Services\Patient\PatientUserLinkService;
use App\Services\Patient\PatientUserLinker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class PatientController
{
    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $limit = $request->query('limit');

        $query = Patient::query()->latest();

        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($builder) use ($like): void {
                $builder
                    ->where('name', 'ilike', $like)
                    ->orWhere('phone', 'ilike', $like)
                    ->orWhere('email', 'ilike', $like)
                    ->orWhere('tax_id', 'ilike', $like);
            });
        }

        if ($limit !== null && is_numeric($limit)) {
            $query->limit(max(1, min(100, (int) $limit)));
        }

        return new JsonResponse([
            'data' => $query->get(),
        ], Response::HTTP_OK);
    }

    public function show(Request $request, string $patientId): JsonResponse
    {
        if (! Str::isUuid($patientId)) {
            return new JsonResponse(['message' => 'Patient not found.'], Response::HTTP_NOT_FOUND);
        }

        $patient = Patient::query()
            ->with([
                'appointments' => fn ($q) => $q->with(['professional', 'clinicRoom'])->latest('start_time_utc'),
            ])
            ->find($patientId);

        if ($patient === null) {
            return new JsonResponse(['message' => 'Patient not found.'], Response::HTTP_NOT_FOUND);
        }

        /** @var User|null $user */
        $user = $request->user();
        $medicalRecords = [];

        if ($user !== null && $user->can(PermissionName::MEDICAL_RECORDS_VIEW->value)) {
            $medicalRecords = MedicalRecord::query()
                ->where('patient_id', $patient->id)
                ->whereNull('parent_record_id')
                ->with(['patient:id,name,phone', 'professional:id,name,specialty', 'createdBy:id,name,email', 'addendums.professional:id,name,specialty'])
                ->latest()
                ->get();
        }

        return new JsonResponse([
            'data' => $patient,
            'medical_records' => $medicalRecords,
            'has_internal_note' => $patient->internal_note !== null && $patient->internal_note !== '',
        ], Response::HTTP_OK);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:150'],
            'tax_id' => ['required', 'string', 'max:18', new ValidCpf()],
            'birth_date' => ['nullable', 'date'],
            'whatsapp_verified' => ['sometimes', 'boolean'],
        ]);

        $normalizedCpf = ValidCpf::normalize($validated['tax_id']);

        if (Patient::query()->where('tax_id', $normalizedCpf)->exists()) {
            throw ValidationException::withMessages([
                'tax_id' => ['A patient with this CPF already exists in this clinic.'],
            ]);
        }

        $patient = Patient::create([
            'id' => (string) Str::uuid(),
            'name' => $validated['name'],
            'phone' => $validated['phone'],
            'email' => $validated['email'] ?? null,
            'tax_id' => $normalizedCpf,
            'birth_date' => $validated['birth_date'] ?? null,
            'metadata' => [
                'whatsapp_verified' => (bool) ($validated['whatsapp_verified'] ?? false),
            ],
        ]);

        PatientUserLinker::link($patient, (string) tenant('id'));
        app(PatientUserLinkService::class)->linkOrCreateForPatient($patient, (string) tenant('id'));

        return new JsonResponse([
            'message' => 'Patient registered successfully.',
            'data' => $patient->fresh(),
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, string $patientId): JsonResponse
    {
        if (! Str::isUuid($patientId)) {
            return new JsonResponse(['message' => 'Patient not found.'], Response::HTTP_NOT_FOUND);
        }

        $patient = Patient::query()->find($patientId);

        if ($patient === null) {
            return new JsonResponse(['message' => 'Patient not found.'], Response::HTTP_NOT_FOUND);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'max:32'],
            'secondary_phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:150'],
            'tax_id' => ['required', 'string', 'max:18', new ValidCpf()],
            'birth_date' => ['nullable', 'date'],
            'gender' => ['nullable', 'string', 'in:M,F,UNINFORMED'],
            'whatsapp_verified' => ['sometimes', 'boolean'],
            'address' => ['nullable', 'array'],
            'address.zip_code' => ['nullable', 'string', 'max:16'],
            'address.street' => ['nullable', 'string', 'max:180'],
            'address.number' => ['nullable', 'string', 'max:24'],
            'address.complement' => ['nullable', 'string', 'max:100'],
            'address.neighborhood' => ['nullable', 'string', 'max:100'],
            'address.city' => ['nullable', 'string', 'max:100'],
            'address.state' => ['nullable', 'string', 'max:8'],
        ]);

        $normalizedCpf = ValidCpf::normalize($validated['tax_id']);

        if (Patient::query()->where('tax_id', $normalizedCpf)->where('id', '!=', $patient->id)->exists()) {
            throw ValidationException::withMessages([
                'tax_id' => ['A patient with this CPF already exists in this clinic.'],
            ]);
        }

        $metadata = is_array($patient->metadata) ? $patient->metadata : [];
        $metadata['secondary_phone'] = $validated['secondary_phone'] ?? null;
        $metadata['gender'] = $validated['gender'] ?? 'UNINFORMED';
        $metadata['address'] = $validated['address'] ?? ($metadata['address'] ?? null);

        $previousPhoneDigits = preg_replace('/\D/', '', (string) $patient->phone);
        $newPhoneDigits = preg_replace('/\D/', '', (string) $validated['phone']);

        if ($previousPhoneDigits !== $newPhoneDigits) {
            $metadata['whatsapp_verified'] = (bool) ($validated['whatsapp_verified'] ?? false);
        } elseif (array_key_exists('whatsapp_verified', $validated)) {
            $metadata['whatsapp_verified'] = (bool) $validated['whatsapp_verified'];
        }

        $patient->update([
            'name' => $validated['name'],
            'phone' => $validated['phone'],
            'email' => $validated['email'] ?? null,
            'tax_id' => $normalizedCpf,
            'birth_date' => $validated['birth_date'] ?? null,
            'metadata' => $metadata,
        ]);

        PatientUserLinker::link($patient, (string) tenant('id'));

        $linkService = app(PatientUserLinkService::class);
        $linkService->linkOrCreateForPatient($patient, (string) tenant('id'));
        $linkService->syncEmailFromClinic($patient, $validated['email'] ?? null);
        $linkService->syncPhoneFromClinic($patient, $validated['phone'] ?? null);

        return new JsonResponse([
            'message' => 'Patient updated successfully.',
            'data' => $patient->fresh(),
        ], Response::HTTP_OK);
    }

    public function linkPortalUser(string $patientId, PatientUserLinkService $linkService): JsonResponse
    {
        $patient = Patient::query()->find($patientId);

        if ($patient === null) {
            return new JsonResponse([
                'message' => 'Patient not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        $user = $linkService->linkOrCreateForPatient($patient, (string) tenant('id'));

        if ($user === null) {
            return new JsonResponse([
                'message' => 'Patient must have an email or valid CPF to link portal access.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse([
            'message' => 'Patient portal user linked successfully.',
            'data' => $patient->fresh(),
        ], Response::HTTP_OK);
    }

    public function revealInternalNote(Request $request, string $patientId): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        /** @var User|null $user */
        $user = $request->user();

        if ($user === null || ! Hash::check($validated['password'], $user->password)) {
            return new JsonResponse([
                'message' => 'Invalid password. Internal note access denied.',
            ], Response::HTTP_FORBIDDEN);
        }

        $patient = Str::isUuid($patientId) ? Patient::query()->find($patientId) : null;

        if ($patient === null) {
            return new JsonResponse(['message' => 'Patient not found.'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse([
            'internal_note' => $patient->internal_note ?? '',
        ], Response::HTTP_OK);
    }

    public function updateInternalNote(Request $request, string $patientId): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
            'internal_note' => ['nullable', 'string', 'max:5000'],
        ]);

        /** @var User|null $user */
        $user = $request->user();

        if ($user === null || ! Hash::check($validated['password'], $user->password)) {
            return new JsonResponse([
                'message' => 'Invalid password. Cannot update internal note.',
            ], Response::HTTP_FORBIDDEN);
        }

        $patient = Str::isUuid($patientId) ? Patient::query()->find($patientId) : null;

        if ($patient === null) {
            return new JsonResponse(['message' => 'Patient not found.'], Response::HTTP_NOT_FOUND);
        }

        $previousPhoneDigits = preg_replace('/\D/', '', (string) $patient->phone);
        $newPhoneDigits = preg_replace('/\D/', '', (string) $validated['phone']);

        if ($previousPhoneDigits !== $newPhoneDigits) {
            $metadata['whatsapp_verified'] = (bool) ($validated['whatsapp_verified'] ?? false);
        } elseif (array_key_exists('whatsapp_verified', $validated)) {
            $metadata['whatsapp_verified'] = (bool) $validated['whatsapp_verified'];
        }

        $patient->update([
            'internal_note' => $validated['internal_note'] ?? null,
        ]);

        return new JsonResponse([
            'message' => 'Internal note updated successfully.',
            'has_internal_note' => $patient->internal_note !== null && $patient->internal_note !== '',
        ], Response::HTTP_OK);
    }
}
