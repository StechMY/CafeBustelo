<?php

namespace App\Models;

use App\Support\WhatsAppContacts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;

class TeamAssignment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['assigned_at' => 'datetime', 'restored_at' => 'datetime', 'is_current' => 'boolean'];
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'admin_id');
    }

    public function commissionUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'commission_user_id');
    }

    public function canRestore(AdminUser $actor): bool
    {
        return $this->admin_id !== null && ! $this->restored_at && $this->is_current
            && ($actor->canManageTeamTransfer('RestoreLogin:TeamTransfer')
                || ($actor->status === 'active' && $actor->isSupport() && (int) $this->admin_id === $actor->id
                    && (int) $actor->managed_user_id === (int) $this->commission_user_id));
    }

    public static function loginNotice(User $user): array
    {
        $admin = $user->teamAssignment?->admin;
        $contacts = $admin?->status === 'active' ? WhatsAppContacts::parse($admin->whatsapp) : null;
        $contact = $contacts ? Arr::random($contacts) : null;
        $number = $contact['number'] ?? null;
        $url = $contact['url'] ?? null;
        if ($number) {
            $text = trim($contact['text']);
            $url .= '?text='.rawurlencode(($text === '' ? '' : $text."\n").'UID '.$user->id);
        }
        if (! $url) {
            $url = Contact::where('status', Contact::STATUS_ACTIVE)->where('link', 'like', 'https://%')
                ->orderBy('sort_order')->orderBy('id')->value('link');
        }

        return [
            'code' => 'team_transfer_pending',
            'uid' => $user->id,
            'message' => __('transfer.contact').' UID '.$user->id,
            'contact_url' => $url,
            'whatsapp' => $number,
        ];
    }
}
