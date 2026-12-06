<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Enums\Tenant\WaitlistShift;
use App\Http\Controllers\Controller;
use App\Models\Tenant\Patient;
use App\Models\Tenant\Professional;
use App\Models\Tenant\WaitlistEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

final class WaitlistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = WaitlistEntry::query()
            ->with(['patient', 'professional', 'appointmentType']);

        if ($request->filled('professional_id')) {
            $query->where('professional_id', (string) $request->query('professional_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }

        if ($request->filled('preferred_shift')) {
            $query->where('preferred_shift', (string) $request->query('preferred_shift'));
        }

        if ($request->filled('preferred_date')) {
            $query->where('preferred_date', (string) $request->query('preferred_date'));
        }

        $search = trim((string) $request->query('search', ''));

        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($sub) use ($like): void {
                $sub->whereHas('patient', fn ($p) => $p->where('name', 'ilike', $like)->orWhere('phone', 'ilike', $like))
                    ->orWhereHas('professional', fn ($pr) => $pr->where('name', 'ilike', $like)->orWhere('specialty', 'ilike', $like));
            });
        }

        $sortDir = strtolower((string) $request->query('sort_direction', 'asc')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy('created_at', $sortDir);

        $perPage = max(1, min(200, (int) $request->integer('per_page', 50)));
        $entries = $query->paginate($perPage);

        return response()->json($entries);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'patient_id' => ['required', 'uuid'],
            'professional_id' => ['required', 'uuid'],
            'preferred_date' => ['required', 'date_format:Y-m-d'],
            'preferred_shift' => ['nullable', 'string', Rule::enum(WaitlistShift::class)],
            'appointment_type_id' => ['nullable', 'uuid'],
        ]);

        $patient = Patient::query()->find($validated['patient_id']);

        if (! $patient) {
            return response()->json([
                'message' => 'Patient not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        $professional = Professional::query()->find($validated['professional_id']);

        if (! $professional) {
            return response()->json([
                'message' => 'Professional not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        $entry = WaitlistEntry::create([
            'id' => (string) Str::uuid(),
            'patient_id' => $patient->id,
            'professional_id' => $professional->id,
            'preferred_date' => $validated['preferred_date'],
            'preferred_shift' => $validated['preferred_shift'] ?? WaitlistShift::ANY->value,
            'appointment_type_id' => $validated['appointment_type_id'] ?? null,
            'status' => 'WAITING',
        ]);

        return response()->json([
            'message' => 'Added to waitlist successfully.',
            'data' => $entry->load(['patient', 'professional']),
        ], Response::HTTP_CREATED);
    }
}
