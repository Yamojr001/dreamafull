<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ChangeEvent;
use App\Models\LifeEvent;
use App\Services\ChangeCheckinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ChangeCheckinController extends Controller
{
    public function __construct(private readonly ChangeCheckinService $checkins) {}

    public function pending(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return response()->json([
            'data' => $this->checkins->pendingFor($user),
            'checkins_enabled' => (bool) $user->checkins_enabled,
            'context_survey_consented' => $user->context_survey_consented_at !== null,
        ]);
    }

    public function respond(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $event = ChangeEvent::query()->where('user_id', $user->id)->findOrFail($id);

        $validated = $request->validate([
            'answers' => ['required', 'array'],
            'answers.when_started' => ['sometimes', 'nullable', 'in:this_week,one_to_four_weeks,over_a_month,not_sure'],
            'answers.expected' => ['sometimes', 'nullable', 'in:yes,no,not_sure'],
            'answers.measurement' => ['sometimes', 'array'],
            'answers.measurement.*' => ['in:new_device,different_lab_or_clinic,not_fasted,different_time_of_day,unsure_if_measured_correctly,nothing_changed,not_sure'],
            'answers.medication' => ['sometimes', 'array'],
            'answers.medication.*' => ['in:started_new,stopped,changed_dose,missed_doses,steroids,herbal_or_traditional,none,not_sure'],
            'answers.food_drink' => ['sometimes', 'array'],
            'answers.food_drink.*' => ['in:more_sugary_drinks,more_sugary_food,less_sugar,new_diet_plan,changed_meal_times,fasting_ramadan,fasting_other,less_food_available,none,not_sure'],
            'answers.activity' => ['sometimes', 'array'],
            'answers.activity.*' => ['in:more_exercise,less_exercise,routine_or_job_change,none,not_sure'],
            'answers.weight_intent' => ['sometimes', 'nullable', 'in:on_purpose,not_on_purpose,not_sure'],
            'answers.health_stress' => ['sometimes', 'array'],
            'answers.health_stress.*' => ['in:recent_illness_or_infection,injury_or_surgery,hospital_stay,poor_sleep,high_stress_or_loss,new_pregnancy,none,not_sure'],
            'answers.environment' => ['sometimes', 'array'],
            'answers.environment.*' => ['in:moved_home_or_city,travelled,very_hot_weather,harmattan_or_cold_dry_weather,changed_drinking_water_or_less_water,new_work_schedule,none,not_sure'],
            'answers.habits' => ['sometimes', 'array'],
            'answers.habits.*' => ['in:started_smoking,quit_smoking,other_habit_changed,none,not_sure'],
            'answers.feeling' => ['sometimes', 'nullable', 'in:better,same,worse,not_sure'],
            'note' => ['sometimes', 'nullable', 'string', 'max:200'],
            'response_seconds' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3600'],
        ]);

        return response()->json($this->checkins->respond($user, $event, $validated));
    }

    public function snooze(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $event = ChangeEvent::query()->where('user_id', $user->id)->findOrFail($id);

        return response()->json($this->checkins->snooze($user, $event));
    }

    public function dismiss(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $event = ChangeEvent::query()->where('user_id', $user->id)->findOrFail($id);
        $turnOff = (bool) $request->boolean('turn_off', false);

        return response()->json($this->checkins->dismiss($user, $event, $turnOff));
    }

    public function listLifeEvents(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $items = $user->lifeEvents()->orderByDesc('started_on')->get()->map(fn (LifeEvent $le) => [
            'id' => $le->id,
            'category' => $le->category,
            'key' => $le->key,
            'started_on' => $le->started_on->toDateString(),
            'note' => $le->note,
            'created_at' => $le->created_at?->toIso8601String(),
        ]);

        return response()->json(['data' => $items]);
    }

    public function storeLifeEvent(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        if ($user->context_survey_consented_at === null) {
            return response()->json([
                'message' => 'Please review and accept the optional context log consent before saving a life event.',
                'requires_context_consent' => true,
            ], 422);
        }

        $validated = $request->validate([
            'category' => ['required', 'in:medication,food_drink,activity,health_stress,environment,habits,measurement,other'],
            'key' => ['required', 'string', 'max:64'],
            'started_on' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        if ($user->gender === 'male' && $validated['key'] === 'new_pregnancy') {
            return response()->json(['message' => 'Invalid event key for account profile.'], 422);
        }

        $note = isset($validated['note']) && is_string($validated['note']) ? trim($validated['note']) : null;
        $event = LifeEvent::query()->create([
            'user_id' => $user->id,
            'category' => $validated['category'],
            'key' => $validated['key'],
            'started_on' => $validated['started_on'],
            'note' => $note === '' ? null : $note,
        ]);

        return response()->json([
            'id' => $event->id,
            'category' => $event->category,
            'key' => $event->key,
            'started_on' => $event->started_on->toDateString(),
            'note' => $event->note,
            'created_at' => $event->created_at?->toIso8601String(),
        ], 201);
    }

    public function insights(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return response()->json($this->checkins->insightsFor($user));
    }

    public function report(Request $request): Response
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $pdf = $this->checkins->buildPatientReportPdf($user);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="dreama-my-report-' . now()->format('Ymd') . '.pdf"',
        ]);
    }
}
