<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Central\PatientUserLink;
use App\Models\Tenant\Appointment;
use App\Models\Tenant\File;
use App\Models\Tenant\Patient;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PatientPortalController
{
    public function clinics(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $links = PatientUserLink::query()
            ->where('user_id', $user->id)
            ->with('tenant:id,name,slug,timezone')
            ->get()
            ->map(static fn (PatientUserLink $link): array => [
                'tenant_id' => $link->tenant_id,
                'patient_id' => $link->patient_id,
                'clinic_name' => $link->tenant?->name,
                'clinic_slug' => $link->tenant?->slug,
                'timezone' => $link->tenant?->timezone ?? 'America/Sao_Paulo',
            ])
            ->values()
            ->all();

        return new JsonResponse(['data' => $links], Response::HTTP_OK);
    }

    public function appointments(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $links = PatientUserLink::query()
            ->where('user_id', $user->id)
            ->with('tenant:id,name,slug,timezone')
            ->get();

        $aggregated = [];

        foreach ($links as $link) {
            $tenant = $link->tenant;

            if ($tenant === null) {
                continue;
            }

            $items = $tenant->run(static fn (): array => Appointment::query()
                    ->where('patient_id', $link->patient_id)
                    ->with(['professional:id,name,specialty', 'clinicRoom:id,name'])
                    ->orderBy('start_time_utc', 'desc')
                    ->get()
                    ->map(static fn (Appointment $apt): array => [
                        'id' => $apt->id,
                        'clinic_id' => $tenant->id,
                        'clinic_name' => $tenant->name,
                        'timezone' => $tenant->timezone ?? 'America/Sao_Paulo',
                        'patient_id' => $apt->patient_id,
                        'start_time_utc' => $apt->start_time_utc?->toIso8601String(),
                        'end_time_utc' => $apt->end_time_utc?->toIso8601String(),
                        'status' => $apt->status->value,
                        'professional' => $apt->professional ? [
                            'id' => $apt->professional->id,
                            'name' => $apt->professional->name,
                            'specialty' => $apt->professional->specialty,
                        ] : null,
                        'clinic_room' => $apt->clinicRoom ? [
                            'id' => $apt->clinicRoom->id,
                            'name' => $apt->clinicRoom->name,
                        ] : null,
                    ])
                    ->all());

            array_push($aggregated, ...$items);
        }

        usort($aggregated, static fn (array $a, array $b): int => strcmp((string) $b['start_time_utc'], (string) $a['start_time_utc']));

        return new JsonResponse(['data' => $aggregated], Response::HTTP_OK);
    }

    public function documents(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $links = PatientUserLink::query()
            ->where('user_id', $user->id)
            ->with('tenant:id,name,slug,timezone')
            ->get();

        $aggregated = [];

        foreach ($links as $link) {
            $tenant = $link->tenant;

            if ($tenant === null) {
                continue;
            }

            $items = $tenant->run(static fn (): array => File::query()
                    ->where('fileable_type', Patient::class)
                    ->where('fileable_id', $link->patient_id)
                    ->orderBy('created_at', 'desc')
                    ->get()
                    ->map(static fn (File $file): array => [
                        'id' => $file->id,
                        'clinic_id' => $tenant->id,
                        'clinic_name' => $tenant->name,
                        'patient_id' => $link->patient_id,
                        'collection' => $file->collection,
                        'original_filename' => $file->original_filename,
                        'mime_type' => $file->mime_type,
                        'size_bytes' => $file->size_bytes,
                        'created_at' => $file->created_at?->toIso8601String(),
                    ])
                    ->all());

            array_push($aggregated, ...$items);
        }

        usort($aggregated, static fn (array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));

        return new JsonResponse(['data' => $aggregated], Response::HTTP_OK);
    }
}
