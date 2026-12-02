<?php

namespace App\Services\LightboxAi;

use App\Exceptions\EnhancementInputException;
use App\Exceptions\StudioProviderException;
use App\Models\LightboxAiEdit;
use App\Support\LockedWrite;

final class EditProgress
{
    public const ACTIVE = ['queued', 'processing', 'reconciling'];

    public function __construct(public readonly LightboxAiEdit $edit) {}

    public function get(string $key): array
    {
        return $this->edit->provider_state[$key] ?? [];
    }

    public function receipt(string $key, array $state): void
    {
        $this->write(['provider_state' => array_replace($this->edit->provider_state ?? [], [$key => $state])]);
    }

    public function begin(string $key, string $provider, string $model, string $account): void
    {
        if ($this->get($key)) {
            throw new StudioProviderException('The provider has not confirmed this request yet.', true);
        }
        app(EditAccess::class)->assertCurrent($this->edit);
        $this->receipt($key, ['provider' => $provider, 'model' => $model, 'account' => $account, 'started_at' => now()->timestamp]);
    }

    public function confirm(string $key, array $fields): void
    {
        $this->receipt($key, array_merge($this->get($key), $fields));
    }

    public function write(array $fields): void
    {
        $this->edit->forceFill($fields);
        $changes = $this->edit->getDirty();
        if ($changes === []) return;
        $updated = LockedWrite::run(fn () => LightboxAiEdit::whereKey($this->edit->id)
            ->whereIn('status', self::ACTIVE)->update($changes), 'lightbox-ai.worker');
        if ($updated !== 1) {
            throw new EnhancementInputException('The edit has expired or is no longer active.');
        }
        $this->edit->syncOriginal();
    }

    public function verifyAccount(string $key, string $account): void
    {
        $saved = $this->get($key);
        if ($saved && ! hash_equals($saved['account'] ?? '', $account)) {
            throw new StudioProviderException('Restore the original provider account to resume this edit.', true);
        }
    }
}
