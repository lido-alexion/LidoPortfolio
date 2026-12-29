<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ChatgptSupervisorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\TransientToken;
use Throwable;

class ChatgptSupervisorController extends Controller
{
    public function __construct(private ChatgptSupervisorService $service) {}

    private function owner(Request $request): int
    {
        $user = $request->user();
        $accessToken = $user?->currentAccessToken();
        abort_unless($user && $user->is_admin && ($accessToken === null || $accessToken instanceof TransientToken)
            && $request->attributes->get('stox_debug_agent_auth') !== true
            && (int) Auth::guard('web')->id() === (int) $user->id
            && (int) $user->id === $this->service->ownerId(), 403);
        return (int) $user->id;
    }

    private function schedule(int $ownerId, int $id): object
    {
        return DB::table('chatgpt_schedules')->where('owner_id', $ownerId)->where('id', $id)->first() ?? abort(404);
    }

    private function validateSchedule(Request $request, int $ownerId, ?int $id = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:100', Rule::unique('chatgpt_schedules')->where('owner_id', $ownerId)->ignore($id)],
            'chat_url' => ['required', 'string', 'max:200'],
            'message' => ['required', 'string', 'min:1', 'max:10000'],
            'interval_seconds' => ['required', 'integer', 'min:600', 'max:604800'],
        ]);
        $data['chat_url'] = $this->service->url($data['chat_url']);
        $data['name'] = trim($data['name']);
        if ($data['name'] === '' || trim($data['message']) === '') {
            abort(422, 'Name and message must contain visible text.');
        }
        return $data;
    }

    public function index(Request $request): JsonResponse
    {
        $ownerId = $this->owner($request);
        $browser = ['available' => false, 'state' => 'setup_required'];
        if ($this->service->configured()) {
            try { $browser = $this->service->companion('/status'); }
            catch (Throwable) { $browser = ['available' => false, 'state' => 'companion_unreachable']; }
        }
        return response()->json(['data' => [
            'configured' => $this->service->configured(), 'owner_id' => $ownerId,
            'browser' => $browser, 'schedules' => $this->service->schedules($ownerId),
            'history' => $this->service->history($ownerId),
        ]])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $ownerId = $this->owner($request);
        $data = $this->validateSchedule($request, $ownerId);
        $id = DB::table('chatgpt_schedules')->insertGetId([
            'owner_id' => $ownerId, 'name' => $data['name'], 'chat_url' => $data['chat_url'],
            'message_cipher' => Crypt::encryptString($data['message']),
            'interval_seconds' => $data['interval_seconds'], 'enabled' => false,
            'manual_due' => false, 'uncertain' => false, 'revision' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return response()->json(['data' => $this->service->present($this->schedule($ownerId, $id))], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $ownerId = $this->owner($request);
        $this->schedule($ownerId, $id);
        $data = $this->validateSchedule($request, $ownerId, $id);
        DB::table('chatgpt_schedules')->where('owner_id', $ownerId)->where('id', $id)->update([
            'name' => $data['name'], 'chat_url' => $data['chat_url'],
            'message_cipher' => Crypt::encryptString($data['message']),
            'interval_seconds' => $data['interval_seconds'], 'enabled' => false,
            'manual_due' => false, 'next_run_at' => null, 'revision' => DB::raw('revision + 1'), 'updated_at' => now(),
        ]);
        $this->cancel($id);
        return response()->json(['data' => $this->service->present($this->schedule($ownerId, $id))]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $ownerId = $this->owner($request);
        DB::transaction(function () use ($ownerId, $id) {
            $row = DB::table('chatgpt_schedules')->where('owner_id', $ownerId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if($row->uncertain, 409, 'Reconcile the uncertain run before deleting.');
            DB::table('chatgpt_schedules')->where('id', $id)->delete();
        });
        $this->cancel($id);
        return response()->json(['ok' => true]);
    }

    public function action(Request $request, int $id, string $action): JsonResponse
    {
        $ownerId = $this->owner($request);
        abort_unless(in_array($action, ['start', 'stop', 'run'], true), 404);
        if ($action !== 'stop') {
            abort_unless($this->service->configured(), 409, 'Private browser companion is not configured.');
            try { $browser = $this->service->companion('/status'); }
            catch (Throwable) { abort(409, 'Private browser companion is unreachable.'); }
            abort_unless(($browser['state'] ?? null) === 'signed_in' && ! ($browser['manual_control'] ?? false), 409,
                'Sign in to the private browser and close manual control first.');
        }
        DB::transaction(function () use ($ownerId, $id, $action) {
            $row = DB::table('chatgpt_schedules')->where('owner_id', $ownerId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($action !== 'stop') {
                abort_if($row->uncertain, 409, 'Reconcile the uncertain run first.');
                abort_if(DB::table('chatgpt_schedules')->where('owner_id', $ownerId)->where('uncertain', true)->exists(), 409, 'Reconcile the account’s uncertain run first.');
                abort_if(DB::table('chatgpt_control_sessions')->where('owner_id', $ownerId)->where('expires_at', '>', now())->exists(), 409, 'Close browser control first.');
            }
            if ($action === 'start') {
                DB::table('chatgpt_schedules')->where('id', $id)->update([
                    'enabled' => true, 'next_run_at' => now()->addSeconds($row->interval_seconds), 'updated_at' => now(),
                ]);
            } elseif ($action === 'run') {
                DB::table('chatgpt_schedules')->where('id', $id)->update(['manual_due' => true, 'updated_at' => now()]);
            } else {
                DB::table('chatgpt_schedules')->where('id', $id)->update([
                    'enabled' => false, 'manual_due' => false, 'next_run_at' => null,
                    'revision' => DB::raw('revision + 1'), 'updated_at' => now(),
                ]);
            }
        });
        if ($action === 'stop') $this->cancel($id);
        return response()->json(['data' => $this->service->present($this->schedule($ownerId, $id))]);
    }

    public function stopAll(Request $request): JsonResponse
    {
        $ownerId = $this->owner($request);
        DB::table('chatgpt_schedules')->where('owner_id', $ownerId)->update([
            'enabled' => false, 'manual_due' => false, 'next_run_at' => null,
            'revision' => DB::raw('revision + 1'), 'updated_at' => now(),
        ]);
        $this->cancel();
        return response()->json(['ok' => true]);
    }

    private function cancel(?int $id = null): void
    {
        if (! $this->service->configured()) return;
        try { $this->service->companion('/cancel', ['schedule_id' => $id]); }
        catch (Throwable) { /* DB revision and final server guard also reject stale work. */ }
    }

    public function reconcile(Request $request, int $id): JsonResponse
    {
        $ownerId = $this->owner($request);
        $data = $request->validate(['outcome' => ['required', Rule::in(['sent', 'not_sent'])]]);
        $this->schedule($ownerId, $id);
        DB::transaction(function () use ($ownerId, $id, $data) {
            $row = DB::table('chatgpt_schedules')->where('owner_id', $ownerId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row && $row->uncertain, 409, 'No uncertain run to reconcile.');
            $run = DB::table('chatgpt_schedule_runs')->where('schedule_id', $id)->where('status', 'uncertain')->orderByDesc('id')->first();
            abort_unless($run && ($run->finished_at || Carbon::parse($run->started_at)->lte(now()->subMinutes(3))), 409, 'Run may still be active; wait before reconciling.');
            DB::table('chatgpt_schedule_runs')->where('id', $run->id)->update([
                'status' => 'reconciled_'.$data['outcome'], 'detail' => 'Owner inspected conversation and reconciled outcome.', 'finished_at' => now(),
            ]);
            DB::table('chatgpt_schedules')->where('id', $id)->update([
                'uncertain' => false, 'last_status' => 'reconciled_'.$data['outcome'], 'last_error' => null,
                'next_run_at' => $row->enabled ? now()->addSeconds($row->interval_seconds) : null,
                'updated_at' => now(),
            ]);
        });
        return response()->json(['data' => $this->service->present($this->schedule($ownerId, $id))]);
    }

    public function guard(Request $request, int $id): JsonResponse
    {
        $token = (string) config('chatgpt_supervisor.service_token');
        abort_unless(strlen($token) >= 32 && hash_equals($token, (string) $request->header('X-Stox-Companion-Token')), 403);
        $run = DB::table('chatgpt_schedule_runs')->where('id', $id)->where('owner_id', $this->service->ownerId())->where('status', 'uncertain')->first();
        $schedule = $run ? DB::table('chatgpt_schedules')->where('id', $run->schedule_id)->first() : null;
        $allowed = $schedule && $schedule->uncertain && (int) $schedule->revision === (int) $run->revision
            && ($schedule->enabled || $run->trigger === 'manual')
            && DB::table('portfolio_users')->where('id', $this->service->ownerId())->where('is_admin', true)->exists()
            && ! DB::table('chatgpt_control_sessions')->where('owner_id', $this->service->ownerId())->where('expires_at', '>', now())->exists();
        return response()->json(['allowed' => (bool) $allowed]);
    }

    private function control(Request $request): int
    {
        $ownerId = $this->owner($request);
        $token = (string) $request->header('X-Chatgpt-Control');
        abort_unless(strlen($token) === 64 && ctype_xdigit($token), 403);
        $updated = DB::table('chatgpt_control_sessions')->where('owner_id', $ownerId)
            ->where('token_hash', hash('sha256', $token))->where('expires_at', '>', now())
            ->update(['expires_at' => now()->addMinutes(10), 'updated_at' => now()]);
        abort_unless($updated === 1, 403);
        return $ownerId;
    }

    public function openControl(Request $request): JsonResponse
    {
        $ownerId = $this->owner($request);
        abort_unless($this->service->configured(), 409, 'Private browser companion is not configured.');
        $token = bin2hex(random_bytes(32));
        DB::transaction(function () use ($ownerId, $token) {
            DB::table('chatgpt_control_sessions')->where('owner_id', $ownerId)->delete();
            DB::table('chatgpt_control_sessions')->insert([
                'owner_id' => $ownerId, 'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        try { $this->service->companion('/control/open', ['expires_seconds' => 600]); }
        catch (Throwable $e) {
            DB::table('chatgpt_control_sessions')->where('owner_id', $ownerId)->delete();
            throw $e;
        }
        return response()->json(['control_token' => $token, 'expires_in_seconds' => 600])->header('Cache-Control', 'no-store');
    }

    public function closeControl(Request $request): JsonResponse
    {
        $ownerId = $this->control($request);
        $this->service->companion('/control/close');
        DB::table('chatgpt_control_sessions')->where('owner_id', $ownerId)->delete();
        return response()->json(['ok' => true]);
    }

    public function frame(Request $request): JsonResponse
    {
        $this->control($request);
        return response()->json($this->service->companion('/control/frame', [], 15))->header('Cache-Control', 'no-store');
    }

    public function input(Request $request): JsonResponse
    {
        $this->control($request);
        $data = $request->validate([
            'type' => ['required', Rule::in(['click', 'text', 'key', 'scroll', 'page', 'conversation'])],
            'x' => ['sometimes', 'integer', 'min:0', 'max:1600'], 'y' => ['sometimes', 'integer', 'min:0', 'max:1200'],
            'text' => ['sometimes', 'string', 'max:2000'],
            'key' => ['sometimes', Rule::in(['Enter', 'Tab', 'Escape', 'Backspace', 'Delete', 'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'])],
            'delta' => ['sometimes', 'integer', 'min:-1000', 'max:1000'],
            'page' => ['sometimes', 'integer', 'min:0', 'max:9'],
            'schedule_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        abort_if($data['type'] === 'text' && ! isset($data['text']), 422);
        if ($data['type'] === 'conversation') {
            abort_unless(isset($data['schedule_id']), 422);
            $data['chat_url'] = $this->service->url($this->schedule($this->service->ownerId(), (int) $data['schedule_id'])->chat_url);
        }
        // Never log input: it may be an OTP, password, or recovery code.
        return response()->json($this->service->companion('/control/input', $data, 15))->header('Cache-Control', 'no-store');
    }

    public function reset(Request $request): JsonResponse
    {
        $this->control($request);
        $data = $request->validate(['confirm' => ['required', Rule::in(['RESET SESSION'])]]);
        return response()->json($this->service->companion('/control/reset', $data, 20));
    }
}
