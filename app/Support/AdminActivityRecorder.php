<?php

namespace App\Support;

use App\Models\AdminActivityLog;
use App\Models\AdminUser;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class AdminActivityRecorder
{
    // Unknown fields (including free text, credentials, bank details and JSON) are logged by name only.
    private const VISIBLE = [
        'status', 'type', 'is_active', 'sort_order', 'level', 'price', 'amount', 'rate_percent',
        'user_id', 'admin_id', 'product_id', 'referrer_id', 'managed_user_id', 'is_virtual',
        'order_status', 'withdraw_status', 'payout_status', 'reviewed_by', 'approval_mode',
        'daily_income', 'duration_days', 'claim_interval_hours', 'total_claims', 'extra_points',
        'daily_limit', 'stock_quantity', 'sold_quantity', 'max_purchase_per_user', 'min_vip_level',
        'allow_coupons', 'product_type', 'available_days', 'start_date', 'end_date', 'available_from', 'available_until',
        'invite_bonus', 'upgrade_bonus', 'discount_percent', 'weight', 'stock', 'deleted_at',
    ];

    public function handle(string $event, array $payload): void
    {
        $model = $payload[0];
        if ($model instanceof AdminActivityLog || ! $model instanceof Model
            || (! str_starts_with($model::class, 'App\\Models\\') && ! $model instanceof Role)
            || Filament::getCurrentPanel()?->getId() !== 'admin') {
            return;
        }

        $admin = auth('admin')->user();
        if (! $admin instanceof AdminUser) {
            return;
        }

        $action = Str::between($event, '.', ':');
        $fields = $action === 'updated' ? $model->getChanges() : $model->getAttributes();
        $fields = Arr::except($fields, ['id', 'created_at', 'updated_at', 'remember_token']);
        if (! $fields) {
            return;
        }

        if ($action === 'updated' && array_key_exists('deleted_at', $fields) && $fields['deleted_at'] === null) {
            $action = 'restored';
        } elseif ($action === 'deleted' && method_exists($model, 'isForceDeleting') && $model->isForceDeleting()) {
            $action = 'forceDeleted';
        }

        $labelField = match (true) {
            $model instanceof Product => 'code',
            $model instanceof User, $model instanceof AdminUser => 'username',
            $model instanceof Setting => 'key',
            $model instanceof Role => 'name',
            default => null,
        };

        $differences = [];
        foreach ($fields as $key => $value) {
            if ($key !== $labelField && ! in_array($key, self::VISIBLE, true)
                && ! ($model instanceof Product && $key === 'name')) {
                $differences[$key] = null;

                continue;
            }

            $before = $model->getRawOriginal($key);
            if ($model->hasCast($key, 'decimal')) {
                $before = $model->getOriginal($key);
                $value = $model->getAttribute($key);
            }
            $differences[$key] = match ($action) {
                'created' => [null, $value],
                'deleted', 'forceDeleted' => [$value, null],
                default => [$before, $value],
            };
        }

        AdminActivityLog::create([
            'admin_id' => $admin->getKey(),
            'admin_username' => $admin->username,
            'ip_address' => request()->ip(),
            'event' => $action,
            'subject_type' => class_basename($model),
            'subject_id' => $model->getKey(),
            'subject_label' => $labelField ? $model->getAttribute($labelField) : null,
            'differences' => $differences,
        ]);
    }
}
