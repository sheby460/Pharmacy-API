<?php

namespace App\Observers;

use App\Services\Audit\AuditLogWriter;
use Illuminate\Database\Eloquent\Model;

class AuditObserver
{
    public function created(Model $model): void
    {
        $this->write($model, 'created', null, $model->getAttributes());
    }

    public function updated(Model $model): void
    {
        $changes = $model->getChanges();
        unset($changes['updated_at']);

        if ($changes === []) {
            return;
        }

        $original = array_intersect_key($model->getRawOriginal(), $changes);
        $this->write($model, 'updated', $original, $changes);
    }

    public function deleted(Model $model): void
    {
        $this->write($model, 'deleted', $model->getAttributes(), null);
    }

    private function write(Model $model, string $event, ?array $old, ?array $new): void
    {
        app(AuditLogWriter::class)->record($model, $event, $old, $new);
    }
}
