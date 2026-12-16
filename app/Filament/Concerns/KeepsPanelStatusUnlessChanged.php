<?php

namespace App\Filament\Concerns;

use App\Models\AuditLog;
use Livewire\Attributes\Locked;

/**
 * A panel edit form writes «وضعیت» only when the person saving it changed it.
 *
 * The form carries the status as it was when the page opened. Saved later for any other field —
 * a price, a name — it wrote that old value back, so a panel switched off from the bot in the
 * meantime came back on by itself. An untouched status is now left to whatever the row holds, and
 * a real change is written to the audit log.
 */
trait KeepsPanelStatusUnlessChanged
{
    /** The status the form was filled with. Locked: the browser must not be able to rewrite it. */
    #[Locked]
    public ?string $statusWhenOpened = null;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $this->statusWhenOpened = isset($data['status']) ? (string) $data['status'] : null;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! array_key_exists('status', $data)) {
            return $data;
        }

        if ($data['status'] === $this->statusWhenOpened) {
            unset($data['status']);

            return $data;
        }

        $current = (string) $this->getRecord()->getAttribute('status');
        if ($data['status'] !== $current) {
            AuditLog::record((int) $this->getRecord()->getAttribute('tenant_id'), 'panel.status', null, $this->getRecord(), [
                'from' => $current, 'to' => $data['status'], 'via' => 'web', 'user_id' => auth()->id(),
            ]);
        }

        $this->statusWhenOpened = (string) $data['status'];

        return $data;
    }
}
