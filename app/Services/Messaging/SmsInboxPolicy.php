<?php

namespace App\Services\Messaging;

use App\Models\Message;
use App\Models\MessageThread;
use App\Models\SmsNumber;
use App\Models\User;
use App\Support\LockedWrite;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Persist conversation intent once, rather than inspecting every message on inbox reads. */
class SmsInboxPolicy
{
    private const BUSINESS_ADDRESS = "(CASE WHEN messages.direction = 'INBOUND' THEN messages.to_address ELSE messages.from_address END)";

    public function isAdmin(?User $user): bool
    {
        return $user && in_array($this->role($user), ['admin', 'superadmin'], true);
    }

    public function canSms(?User $user): bool
    {
        return $user && $user->isAccountEligibleForAuthentication()
            && in_array($this->role($user), ['admin', 'superadmin', 'editingmanager', 'salesrep', 'photographer'], true)
            && app(\App\Services\RolePermissionService::class)->userCan($user, 'messaging-sms', 'view');
    }

    public function canView(?User $user, MessageThread $thread): bool
    {
        return $thread->channel === 'SMS' && $this->canSms($user)
            && ($thread->sms_inbox_active || $this->isAdmin($user))
            && ($this->role($user) !== 'photographer' || $this->forUser(MessageThread::query()->whereKey($thread->id), $user)->exists());
    }

    public function canSharedInbox(?User $user): bool
    {
        return $this->canSms($user) && $this->role($user) !== 'photographer';
    }

    public function isSuperadmin(?User $user): bool
    {
        return $user && $this->role($user) === 'superadmin';
    }

    public function businessNumber(MessageThread $thread): ?string
    {
        $latest = $thread->relationLoaded('latestSmsMessage') ? $thread->getRelation('latestSmsMessage') : null;
        if (! $latest) {
            return null;
        }

        return $this->normalizeLine((string) ($latest->direction === 'INBOUND' ? $latest->to_address : $latest->from_address));
    }

    private function normalizeLine(string $address): ?string
    {
        $digits = $this->phone($address);

        return $digits ? '+'.$digits : null;
    }

    public function personNumber(MessageThread $thread): ?string
    {
        $latest = $thread->relationLoaded('latestSmsMessage') ? $thread->getRelation('latestSmsMessage') : null;
        if (! $latest || $thread->sms_group_id) {
            return null;
        }
        $digits = $this->phone((string) ($latest->direction === 'INBOUND' ? $latest->from_address : $latest->to_address));

        return $digits ? '+'.$digits : null;
    }

    public function threadForGroup(int $groupId, string $business): ?MessageThread
    {
        $business = $this->phone($business);
        if (! $business) {
            return null;
        }

        return MessageThread::query()->where('channel', 'SMS')->where('sms_group_id', $groupId)
            ->where(fn ($q) => $this->currentPair($q, null, $business))
            ->whereHas('messages', fn ($q) => $this->visibleMessages($q)->where('direction', 'OUTBOUND')
                ->whereRaw($this->phoneSql('from_address').' = ?', [$business]))
            ->orderByDesc('last_message_at')->orderByDesc('id')->first();
    }

    public function forUser(Builder $query, User $user): Builder
    {
        if ($this->role($user) !== 'photographer') {
            return $query;
        }
        $phones = array_values(array_filter(array_unique([$this->phone((string) $user->phone), $this->phone((string) $user->phonenumber)])));

        return $query->whereNull('sms_group_id')->whereHas('contact', function ($contact) use ($user, $phones) {
            $contact->where('user_id', $user->id);
            foreach ($phones as $phone) {
                $contact->orWhereRaw($this->phoneSql('phone').' = ?', [$phone]);
            }
        });
    }

    public function photographerRecipients(MessageThread $thread): array
    {
        if (! $thread->sms_inbox_active || $thread->sms_group_id) {
            return [];
        }
        $contact = $thread->contact;
        $phone = $this->phone((string) $contact?->phone);

        return User::query()->where(fn ($roles) => $roles->where('role', 'photographer')->orWhereJsonContains('secondary_roles', 'photographer'))->where(function ($users) use ($contact, $phone) {
            $users->where('id', $contact?->user_id ?? 0);
            if ($phone) {
                $users->orWhereRaw($this->phoneSql('phone').' = ?', [$phone])
                    ->orWhereRaw($this->phoneSql('phonenumber').' = ?', [$phone]);
            }
        })->get()->filter(fn ($user) => $this->canSms($user))->pluck('id')->all();
    }

    public function visibleMessages(Builder $query): Builder
    {
        return $query->where('channel', 'SMS')->where(fn ($q) => $q->where('hidden_from_inbox', false)->orWhereNull('hidden_from_inbox'));
    }

    public function kind(Message $message): string
    {
        if ($message->channel !== 'SMS' || $message->hidden_from_inbox) {
            return 'hidden';
        }
        if ($message->direction === 'INBOUND') {
            return app(SmsReactionParser::class)->parse((string) $message->body_text) ? 'reaction' : 'incoming';
        }
        $intent = data_get($message->metadata, 'sms_inbox.kind');
        if ($intent === 'manual') {
            return 'manual';
        }
        if ($intent === 'system') {
            return 'system';
        }

        // Legacy MANUAL also includes one-click shoot notifications. Only a
        // free-form staff message starts a conversation; templates never do.
        return strtoupper((string) $message->send_source) === 'MANUAL'
            && $message->created_by && ! $message->template_id && ! $message->related_invoice_id
            && ! data_get($message->metadata, 'manual_delivery')
            && in_array(data_get($message->metadata, 'sms_notification.category'), [null, 'other'], true)
            ? 'manual' : 'system';
    }

    public function record(Message $message): void
    {
        if (! $message->thread_id || ! in_array($kind = $this->kind($message), ['incoming', 'manual'], true)) {
            return;
        }
        // A failed staff text belongs in the inbox, but does not answer a question.
        $updates = ['sms_inbox_active' => true];
        if ($kind === 'incoming' || ! $this->failedSend($message->status)) {
            $updates['sms_needs_reply'] = $kind === 'incoming';
        }
        LockedWrite::run(fn () => DB::table('message_threads')->where('id', $message->thread_id)->where('channel', 'SMS')
            ->update($updates), 'sms.inbox.record');
    }

    private function failedSend(?string $status): bool
    {
        return in_array($status, ['FAILED', 'CANCELLED', 'BLOCKED'], true);
    }

    public function deliveryChanged(Message $message): void
    {
        // Ordinary queued -> sent -> delivered updates require no extra queries.
        if (! $message->thread_id || $this->failedSend($message->getRawOriginal('status')) === $this->failedSend($message->status)
            || $this->kind($message) !== 'manual') {
            return;
        }

        // A late failure may have been superseded by a retry or a newer question.
        // Only reconsider this conversation. Never change unread receipts or its line.
        LockedWrite::run(fn () => DB::transaction(function () use ($message) {
            $thread = DB::table('message_threads')->where('id', $message->thread_id)->where('channel', 'SMS');
            $current = (clone $thread)->lockForUpdate()->value('sms_needs_reply');
            if ($current === null) {
                return;
            }
            $next = $this->latestReplyState(Message::query()->where('thread_id', $message->thread_id)) ?? false;
            if ((bool) $current !== $next) {
                $thread->update(['sms_needs_reply' => $next]);
            }
        }), 'sms.inbox.delivery');
    }

    private function latestReplyState(Builder $messages): ?bool
    {
        foreach ($this->visibleMessages($messages)->orderByDesc('created_at')->orderByDesc('id')->cursor() as $candidate) {
            $kind = $this->kind($candidate);
            if ($kind === 'incoming' || ($kind === 'manual' && ! $this->failedSend($candidate->status))) {
                return $kind === 'incoming';
            }
        }

        return null;
    }

    /**
     * For a message stored after newer ones (a replayed text keeps its arrival
     * time). record() has just set the reply state from it; the newest
     * incoming or manual message decides instead, as in backfill().
     */
    public function recordBackdated(Message $message): void
    {
        if (! $message->thread_id || ! $message->created_at || ! in_array($this->kind($message), ['incoming', 'manual'], true)) {
            return;
        }
        $needsReply = $this->latestReplyState(Message::query()->where('thread_id', $message->thread_id)
            ->where('created_at', '>', $message->created_at));
        if ($needsReply !== null) {
            LockedWrite::run(fn () => DB::table('message_threads')->where('id', $message->thread_id)->where('channel', 'SMS')
                ->update(['sms_needs_reply' => $needsReply]), 'sms.inbox.record');
        }
    }

    /** Match MessageThread::latestSmsMessage, including the tie-breaker for same-second texts. */
    private function latestVisibleText(): Builder
    {
        return $this->visibleMessages(Message::query())
            ->whereColumn('messages.thread_id', 'message_threads.id')
            ->whereNotNull('messages.created_at') // The latestSmsMessage MAX(created_at) join excludes undated rows.
            ->orderByDesc('messages.created_at')->orderByDesc('messages.id')->limit(1);
    }

    /** @return list<array{number: string, label: ?string, unanswered?: int}> */
    public function lineOptions(Builder $visibleThreads, bool $counts = false): array
    {
        $latest = $this->latestVisibleText()->selectRaw(self::BUSINESS_ADDRESS);
        $visible = (clone $visibleThreads)->withoutEagerLoads()->reorder()->selectSub($latest, 'business');
        if (! $counts) {
            $numbers = $visible->distinct()->toBase()->pluck('business')
                ->map(fn ($address) => $this->normalizeLine((string) $address))->filter()->unique();

            return $this->describeLines($numbers->mapWithKeys(fn ($number) => [$number => null])->all());
        }

        $totals = [];
        $visible->addSelect('message_threads.sms_needs_reply');
        foreach (DB::query()->fromSub($visible, 'visible_threads')->groupBy('business')
            ->selectRaw('business, SUM(CASE WHEN sms_needs_reply THEN 1 ELSE 0 END) AS unanswered')->get() as $row) {
            if ($line = $this->normalizeLine((string) $row->business)) {
                $totals[$line] = ($totals[$line] ?? 0) + (int) $row->unanswered;
            }
        }

        return $this->describeLines($totals);
    }

    /** @param array<string, int|null> $totals Visible business numbers and optional unanswered counts. */
    public function describeLines(array $totals): array
    {
        $numbers = collect(array_keys($totals))->sort()->values();
        if ($numbers->isEmpty()) {
            return [];
        }

        // A configured line may use national formatting. Only enrich numbers already visible in this scope.
        $digits = $this->phoneSql('phone_number');
        $labels = SmsNumber::query()->where('provider', 'TELNYX')
            ->whereIn(DB::raw($digits), $numbers->map(fn ($number) => substr($number, 1)))
            ->orderBy('is_default')->orderBy('id')->selectRaw("{$digits} as digits, label")->toBase()->pluck('label', 'digits');

        return $numbers->map(fn ($number) => ['number' => $number, 'label' => $labels->get(substr($number, 1))]
            + ($totals[$number] === null ? [] : ['unanswered' => $totals[$number]]))->all();
    }

    public function filterLatestText(Builder $threads, ?string $line, bool $incoming = false): Builder
    {
        if ($line === null) {
            return $incoming ? $threads->where($this->latestVisibleText()->select('direction'), '=', 'INBOUND') : $threads;
        }

        // Evaluate both conditions on one latest row. Filtering before LIMIT would match an older inbound text.
        $address = $incoming ? "(CASE WHEN messages.direction = 'INBOUND' THEN messages.to_address END)" : self::BUSINESS_ADDRESS;
        $latest = $this->latestVisibleText()->selectRaw($this->phoneSql($address));

        return $threads->where($latest, '=', substr($line, 1));
    }

    /**
     * For a message stored after newer ones (a replayed text keeps its arrival
     * time). record() has just set the reply state from it; the newest
     * incoming or manual message decides instead, as in backfill().
     */
    public function recordBackdated(Message $message): void
    {
        if (! $message->thread_id || ! $message->created_at || ! in_array($this->kind($message), ['incoming', 'manual'], true)) {
            return;
        }
        $latestKind = null;
        foreach (Message::query()->where('thread_id', $message->thread_id)->where('channel', 'SMS')
            ->where('created_at', '>', $message->created_at)->orderByDesc('created_at')->orderByDesc('id')->cursor() as $newer) {
            if (in_array($kind = $this->kind($newer), ['incoming', 'manual'], true)) {
                $latestKind = $kind;
                break;
            }
        }
        if ($latestKind !== null) {
            LockedWrite::run(fn () => DB::table('message_threads')->where('id', $message->thread_id)->where('channel', 'SMS')
                ->update(['sms_needs_reply' => $latestKind === 'incoming']), 'sms.inbox.record');
        }
    }

    /** Shared by HTTP, realtime and badges; editing managers retain broad access. */
    public function scope(Builder $query, string $scope = 'inbox'): Builder
    {
        return $query->where('sms_inbox_active', $scope !== 'system')
            ->whereHas('messages', fn ($q) => $this->visibleMessages($q));
    }

    public function channels(MessageThread $thread, ?Message $message = null): array
    {
        if ($message?->hidden_from_inbox) {
            return [];
        }
        $channels = [new PrivateChannel($thread->sms_inbox_active ? 'sms.thread-list' : 'sms.system-thread-list')];
        if ($message && $thread->sms_inbox_active) {
            $channels[] = new PrivateChannel('sms.thread.'.$thread->id);
        }
        foreach ($this->photographerRecipients($thread) as $userId) {
            $channels[] = new PrivateChannel('sms.user.'.$userId);
        }

        return $channels;
    }

    /** SMS identity is the two telephone endpoints, independent of an email address. */
    public function threadForPair(string $person, string $business): ?MessageThread
    {
        $person = $this->phone($person);
        $business = $this->phone($business);
        if (! $person || ! $business) {
            return null;
        }
        $query = Message::query()->where('channel', 'SMS')
            ->whereHas('thread', fn ($q) => $q->where('channel', 'SMS')->whereNull('sms_group_id')
                ->where(fn ($pair) => $this->currentPair($pair, $person, $business)))
            ->where(fn ($q) => $this->pair($q, $person, $business))
            ->orderByDesc('created_at')->orderByDesc('id');
        $message = (clone $query)->whereHas('thread', fn ($q) => $q->where('sms_inbox_active', true))->first()
            ?? $query->first();

        return $message?->thread;
    }

    /** Include legacy split reminders only for exact person/business endpoints. */
    public function history(MessageThread $thread): Collection
    {
        $messages = $this->visibleMessages($thread->messages()->getQuery())->orderBy('created_at')->orderBy('id')->get();
        if ($thread->sms_group_id || $messages->isEmpty()) {
            return $messages;
        }
        $pairs = [];
        foreach ($messages as $message) {
            $from = $this->phone((string) $message->from_address);
            $to = $this->phone((string) $message->to_address);
            if ($from && $to) {
                $person = $message->direction === 'INBOUND' ? $from : $to;
                $business = $message->direction === 'INBOUND' ? $to : $from;
                $pairs[$person.'|'.$business] = [$person, $business];
            }
        }
        if ($pairs === []) {
            return $messages;
        }
        $context = $this->visibleMessages(Message::query())->where('direction', 'OUTBOUND')
            ->where('thread_id', '!=', $thread->id)
            ->whereHas('thread', fn ($q) => $q->where('channel', 'SMS')->whereNull('sms_group_id')->where('sms_inbox_active', false))
            ->where(function ($q) use ($pairs) {
                foreach (array_slice(array_values($pairs), 0, 20) as [$person, $business]) {
                    $q->orWhere(fn ($pair) => $pair->whereRaw($this->phoneSql('from_address').' = ?', [$business])
                        ->whereRaw($this->phoneSql('to_address').' = ?', [$person]));
                }
            })->orderByDesc('created_at')->orderByDesc('id')->limit(2000)->get();

        return $messages->concat($context)->unique('id')->sort(function (Message $left, Message $right) {
            return ($left->created_at <=> $right->created_at) ?: ($left->id <=> $right->id);
        })->values();
    }

    /** Search the same legacy reminder context that history() is allowed to display. */
    public function searchContext(Builder $query, string $pattern): Builder
    {
        // Find matching reminder pairs once. A correlated EXISTS here used to
        // rescan all reminders for every message in every candidate thread.
        // DISTINCT keeps this a materialized relation in SQLite, allowing a
        // lookup by its normalized pair instead of repeatedly scanning bodies.
        $context = DB::table('messages as sms_context')
            ->join('message_threads as context_threads', 'context_threads.id', '=', 'sms_context.thread_id')
            ->where('context_threads.channel', 'SMS')->where('context_threads.sms_inbox_active', false)->whereNull('context_threads.sms_group_id')
            ->where('sms_context.channel', 'SMS')->where('sms_context.direction', 'OUTBOUND')
            ->where(fn ($visible) => $visible->where('sms_context.hidden_from_inbox', false)->orWhereNull('sms_context.hidden_from_inbox'))
            ->whereRaw("LOWER(COALESCE(sms_context.body_text, '')) LIKE LOWER(?) ESCAPE '\\'", [$pattern])
            ->select('sms_context.thread_id as context_thread_id')
            ->selectRaw($this->phoneSql('sms_context.from_address').' as business')
            ->selectRaw($this->phoneSql('sms_context.to_address').' as person')
            ->distinct();
        $business = "(CASE WHEN messages.direction = 'INBOUND' THEN messages.to_address ELSE messages.from_address END)";
        $person = "(CASE WHEN messages.direction = 'INBOUND' THEN messages.from_address ELSE messages.to_address END)";
        $threads = $this->visibleMessages(Message::query())
            ->joinSub($context, 'context_matches', function ($join) use ($business, $person) {
                $join->on('context_matches.context_thread_id', '!=', 'messages.thread_id')
                    ->whereRaw('context_matches.business = '.$this->phoneSql($business))
                    ->whereRaw('context_matches.person = '.$this->phoneSql($person));
            })->select('messages.thread_id');

        return $query->whereNull('sms_group_id')->whereIn('message_threads.id', $threads);
    }

    private function pair(Builder $query, string $person, string $business): void
    {
        $query->where(fn ($q) => $q->whereRaw($this->phoneSql('from_address').' = ?', [$person])
            ->whereRaw($this->phoneSql('to_address').' = ?', [$business]))
            ->orWhere(fn ($q) => $q->whereRaw($this->phoneSql('from_address').' = ?', [$business])
                ->whereRaw($this->phoneSql('to_address').' = ?', [$person]));
    }

    private function currentPair(Builder $threads, ?string $person, string $business): void
    {
        $threads->whereDoesntHave('latestSmsMessage')->orWhereHas('latestSmsMessage', function ($latest) use ($person, $business) {
            $latest->whereRaw($this->phoneSql("(CASE WHEN messages.direction = 'INBOUND' THEN messages.to_address ELSE messages.from_address END)").' = ?', [$business]);
            if ($person) {
                $latest->whereRaw($this->phoneSql("(CASE WHEN messages.direction = 'INBOUND' THEN messages.from_address ELSE messages.to_address END)").' = ?', [$person]);
            }
        });
    }

    private function phone(string $value): ?string
    {
        if (! preg_match('/^[+0-9 ().-]+$/D', $value)) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $value);
        $digits = strlen($digits) === 10 ? '1'.$digits : $digits;

        return strlen($digits) >= 11 && strlen($digits) <= 15 ? $digits : null;
    }

    public function phoneSql(string $column): string
    {
        $digits = $column;
        foreach (['+', ' ', '(', ')', '.', '-'] as $separator) {
            $digits = "REPLACE({$digits}, '{$separator}', '')";
        }

        $national = DB::connection()->getDriverName() === 'mysql' ? "CONCAT('1', {$digits})" : "'1' || {$digits}";

        return "(CASE WHEN LENGTH({$digits}) = 10 THEN {$national} ELSE {$digits} END)";
    }

    /** One-time migration/recovery helper; no message bodies or unread receipts are rewritten. */
    public function backfill(): void
    {
        $states = [];
        Message::query()->where('channel', 'SMS')->whereNotNull('thread_id')->chunkById(500, function ($messages) use (&$states) {
            foreach ($messages as $message) {
                $kind = $this->kind($message);
                if (! in_array($kind, ['incoming', 'manual'], true)) {
                    continue;
                }
                if ($kind === 'manual' && $this->failedSend($message->status)) {
                    $states[$message->thread_id] ??= ['key' => '', 'needs_reply' => false];
                    continue;
                }
                $key = ($message->created_at?->format('Y-m-d H:i:s.u') ?? '').str_pad((string) $message->id, 20, '0', STR_PAD_LEFT);
                if (! isset($states[$message->thread_id]) || strcmp($key, $states[$message->thread_id]['key']) > 0) {
                    $states[$message->thread_id] = ['key' => $key, 'needs_reply' => $kind === 'incoming'];
                }
            }
        });
        foreach ($states as $threadId => $state) {
            LockedWrite::run(fn () => DB::table('message_threads')->where('id', $threadId)->where('channel', 'SMS')->update([
                'sms_inbox_active' => true,
                'sms_needs_reply' => $state['needs_reply'],
            ]), 'sms.inbox.backfill');
        }
    }

    private function role(User $user): string
    {
        $roles = array_map(function ($role) {
            $role = strtolower(str_replace(['_', '-', ' '], '', trim((string) $role)));

            return in_array($role, ['rep', 'representative'], true) ? 'salesrep' : $role;
        }, [$user->role, ...((array) $user->secondary_roles)]);
        foreach (['superadmin', 'admin', 'editingmanager', 'salesrep', 'photographer'] as $role) {
            if (in_array($role, $roles, true)) {
                return $role;
            }
        }

        return $roles[0] ?? '';
    }
}
