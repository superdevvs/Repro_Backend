<?php

namespace App\Http\Controllers\API;

use App\Models\User;
use App\Services\ClientCheckins;
use App\Services\Users\ImpersonationAccess;
use App\Support\LockedWrite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CheckinController
{
    public function __construct(private ClientCheckins $service) {}

    private function actor(Request $r, bool $admin = false): User
    {
        $u = $r->user();
        abort_if($r->attributes->get('is_impersonating') || $r->hasHeader('X-Impersonate-User-Id') || ! in_array($u->role, $admin ? ['admin', 'superadmin'] : ['client'], true), 403);

        return $u;
    }

    public function preference(Request $r)
    {
        $id = $this->actor($r)->id;
        if ($r->isMethod('put')) {
            $r->validate(['enabled' => 'required|boolean']);
            LockedWrite::run(fn () => DB::table('checkin_preferences')->upsert([['user_id' => $id, 'enabled' => $r->boolean('enabled')]], ['user_id'], ['enabled']));
        }

        return ['enabled' => $this->service->enabled($id)];
    }

    public function offer(Request $r)
    {
        return ['offer' => $this->service->offer($this->actor($r))];
    }

    public function respond(Request $r, string $id)
    {
        $user = $this->actor($r);
        $query = DB::table('client_checkins')->where('id', $id)->where('user_id', $user->id);
        $row = $query->first();
        abort_unless($row, 404);
        abort_unless($this->service->enabled($user->id) && $row->offered_at >= now()->subDay()->toDateTimeString(), 409);
        $q = json_decode($row->question, true);
        $skip = $r->boolean('skip');
        $allowed = match ($q['type']) {
            'faces','stars' => range(1, 5),'score' => range(0, 10),'choice' => $q['options'],'photos' => ['Bright and airy', 'Natural and realistic', 'Vibrant and colorful', 'Warm and inviting'],'recap' => ['acknowledged'],default => null
        };
        $r->validate(['skip' => 'sometimes|boolean', 'answer' => $skip ? 'prohibited' : ['required', 'string', 'max:300', ...($allowed ? [Rule::in($allowed)] : [])], 'comment' => 'nullable|string|max:300']);
        $answer = $skip ? null : trim($r->answer);
        $state = $skip ? 'skipped' : ($q['type'] === 'recap' ? 'acknowledged' : 'answered');
        $comment = $skip ? null : $r->input('comment');
        if ($row->state === $state && $row->answer === $answer && $row->comment === $comment) {
            return ['ok' => true];
        }
        $flag = ! $skip && (in_array($q['type'], ['faces', 'stars']) ? (int) $answer <= 2 : ($q['type'] === 'score' && (int) $answer <= 6));
        abort_unless(LockedWrite::run(fn () => $query->where('state', 'shown')->update(['state' => $state, 'answer' => $answer, 'comment' => $comment, 'flagged' => $flag, 'answered_at' => now()])), 409);

        return ['ok' => true];
    }

    public function save(Request $r)
    {
        $this->actor($r, true);
        $settings = $this->service->settings();
        $v = $r->validate(['version' => 'required|integer', 'enabled' => 'required|boolean', 'automatic_summary' => 'required|boolean', 'days' => 'required|integer|min:7|max:90', 'recap' => 'nullable|string|max:400', 'questions' => 'required|array|list|size:'.count($settings['questions']), 'questions.*.prompt' => 'required|string|max:130', 'questions.*.art' => 'required|integer|min:1|max:14', 'questions.*.enabled' => 'required|boolean', 'questions.*.start' => 'nullable|date_format:Y-m-d', 'questions.*.audience' => 'required|in:all,regular,frequent,occasional']);
        foreach ($settings['questions'] as $i => $q) {
            $v['questions'][$i] = array_replace($q, array_intersect_key($v['questions'][$i], array_flip(['prompt', 'art', 'enabled', 'start', 'audience'])));
        }
        $version = (int) $v['version'];
        unset($v['version']);
        $data = ['version' => $version + 1, 'settings' => json_encode($v)];
        $table = DB::table('checkin_campaigns');
        abort_unless(LockedWrite::run(fn () => $version ? $table->where('version', $version)->update($data) : $table->insertOrIgnore(['id' => 1] + $data)), 409);

        return $this->service->settings();
    }

    public function report(Request $r)
    {
        $this->actor($r, true);
        $all = DB::table('client_checkins');
        $weeks = (clone $all)->where('topic', '!=', 'recap')->selectRaw("week, count(*) offers, sum(case when state='answered' then 1 else 0 end) answers, sum(flagged) flags")->groupBy('week')->orderByDesc('week')->limit(14)->get();
        $rows = $all->join('users', 'users.id', '=', 'client_checkins.user_id')->where('client_checkins.state', 'answered')->when($r->boolean('open'), fn ($b) => $b->whereNull('resolved_at')->where('flagged', true))->latest('answered_at')->paginate(20, ['client_checkins.*', 'users.name']);
        $rows->through(function ($row) {
            $row->question = json_decode($row->question, true);

            return $row;
        });

        return ['weeks' => $weeks, 'responses' => $rows, 'campaign' => $this->service->settings(), 'reps' => User::whereIn('role', ['salesRep', 'sales_rep', 'salesrep'])->get(['id', 'name'])];
    }

    public function followup(Request $r, string $id)
    {
        $this->actor($r, true);
        $r->validate(['assigned_to' => 'present|nullable|integer', 'resolved' => 'required|boolean']);
        $query = DB::table('client_checkins')->where('id', $id)->where('client_checkins.state', 'answered');
        $row = $query->first();
        abort_unless($row, 404);
        if ($r->assigned_to !== null) {
            $rep = User::findOrFail($r->assigned_to);
            abort_unless(in_array($rep->role, ['salesRep', 'sales_rep', 'salesrep']) && app(ImpersonationAccess::class)->canImpersonate($rep, User::findOrFail($row->user_id)), 422);
        }
        LockedWrite::run(fn () => $query->update(['assigned_to' => $r->assigned_to, 'resolved_at' => $r->resolved ? now() : null]));

        return ['ok' => true];
    }

    public function mine(Request $r)
    {
        $user = $r->user();
        abort_unless(in_array($user->role, ['salesRep', 'sales_rep', 'salesrep']) && ! $r->hasHeader('X-Impersonate-User-Id'), 403);
        $rows = DB::table('client_checkins')->where('assigned_to', $user->id)->whereNull('resolved_at')->get();
        $clients = User::whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');

        return $rows->filter(fn ($row) => isset($clients[$row->user_id]) && app(ImpersonationAccess::class)->canImpersonate($user, $clients[$row->user_id]))->map(function ($row) use ($clients) {
            $row->name = $clients[$row->user_id]->name;
            $row->question = json_decode($row->question, true);

            return $row;
        })->values();
    }

    public function summary(Request $r)
    {
        $this->actor($r, true);
        $week = $r->validate(['week' => 'required|date_format:Y-m-d'])['week'];
        $summary = $this->service->summary($week);
        abort_unless($summary, 422);

        return ['summary' => $summary];
    }
}
