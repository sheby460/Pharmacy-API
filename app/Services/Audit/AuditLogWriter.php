<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class AuditLogWriter
{
    private const SENSITIVE_KEY_PARTS = [
        'password',
        'secret',
        'token',
        'credential',
        'authorization',
        'recovery_code',
        'private_key',
        'api_key',
        'pin',
        'cvv',
        'otp',
    ];

    public function record(Model $model, string $event, ?array $old, ?array $new): void
    {
        $request = request();

        AuditLog::query()->create([
            'user_id' => Auth::id(),
            'event' => $event,
            'auditable_type' => $model::class,
            'auditable_id' => (string) $model->getKey(),
            'old_values' => $old === null ? null : $this->clean($old),
            'new_values' => $new === null ? null : $this->clean($new),
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
        ]);
    }

    private function clean(array $values): array
    {
        $cleaned = [];

        foreach ($values as $key => $value) {
            $normalizedKey = strtolower((string) $key);
            foreach (self::SENSITIVE_KEY_PARTS as $sensitivePart) {
                if (str_contains($normalizedKey, $sensitivePart)) {
                    continue 2;
                }
            }

            $cleaned[$key] = is_array($value) ? $this->clean($value) : $value;
        }

        return $cleaned;
    }
}
