<?php

namespace App\Services;

use App\Models\ContentBlock;
use App\Models\ContentReport;
use App\Models\SprayGuest;
use App\Models\User;
use App\Models\Wish;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Report and block for guest content. A host reports or blocks content on
 * their own walls and events; reported content is hidden at once and our
 * team is emailed to review it within 24 hours.
 */
class ModerationService
{
    public const TYPES = ['wish', 'spray_message'];
    public const REASONS = ['spam', 'abusive', 'sexual', 'hate', 'other'];

    /** Same key for a guest across wishes and photos (device token, else IP). */
    public static function guestKey(?string $token, ?string $ip): string
    {
        return PhotoWallService::uploaderKey($token, $ip);
    }

    public static function sprayKey(SprayGuest $guest): string
    {
        return hash_hmac('sha256', 'e:' . strtolower(trim((string) $guest->email)), (string) config('app.key'));
    }

    public static function isBlocked(int $ownerId, ?string $key): bool
    {
        return $key !== null && ContentBlock::where('user_id', $ownerId)->where('sender_key', $key)->exists();
    }

    /** The content, if this user owns the wall or event it was posted on. */
    public function find(User $user, string $type, int $id): Wish|SprayGuest|null
    {
        if ($type === 'wish') {
            $wish = Wish::with('wall')->find($id);

            return $wish && $wish->wall && $wish->wall->user_id === $user->id ? $wish : null;
        }
        $guest = SprayGuest::with('event')->find($id);

        return $guest && $guest->event && $guest->event->user_id === $user->id ? $guest : null;
    }

    public function report(User $user, string $type, Wish|SprayGuest $item, string $reason, ?string $details): ContentReport
    {
        $excerpt = $item instanceof Wish
            ? $item->name . ': ' . $item->message
            : ($item->display_name ?: 'Anonymous') . ': ' . $item->message;

        $this->hide($item);

        $report = ContentReport::create([
            'reporter_id' => $user->id, 'content_type' => $type, 'content_id' => $item->id,
            'reason' => $reason, 'details' => $details ? mb_substr($details, 0, 500) : null, 'excerpt' => $excerpt,
        ]);

        $to = config('app.alert_email') ?: 'support@cherishlyng.com';
        try {
            Mail::raw(
                "A host reported guest content. It is hidden already; please review within 24 hours.\n\n"
                . "Report #{$report->id}\nType: {$type} #{$item->id}\nReason: {$reason}\n"
                . ($details ? "Host's note: {$details}\n" : '')
                . "Reported by: {$user->email} (user #{$user->id})\n\nContent:\n{$excerpt}\n",
                fn ($m) => $m->to($to)->subject("Content report #{$report->id}: {$reason}")
            );
        } catch (\Throwable $e) {
            Log::warning('Content report email failed', ['report' => $report->id, 'error' => $e->getMessage()]);
        }

        return $report;
    }

    /** Hides everything from this sender on the host's walls and events, now and later. */
    public function block(User $user, Wish|SprayGuest $item): void
    {
        $key = $item instanceof Wish ? $item->sender_key : self::sprayKey($item);
        $label = $item instanceof Wish ? $item->name : ($item->display_name ?: 'Anonymous guest');

        $this->hide($item);
        if (!$key) {
            return; // older wishes have no sender key: hiding this one is all we can do
        }

        ContentBlock::firstOrCreate(['user_id' => $user->id, 'sender_key' => $key], ['label' => mb_substr((string) $label, 0, 80)]);

        Wish::where('sender_key', $key)
            ->whereIn('wall_id', fn ($q) => $q->select('id')->from('memory_walls')->where('user_id', $user->id))
            ->update(['is_hidden' => true]);

        if ($item instanceof SprayGuest) {
            SprayGuest::whereIn('event_id', fn ($q) => $q->select('id')->from('events')->where('user_id', $user->id))
                ->where('email', strtolower(trim((string) $item->email)))
                ->update(['message_hidden' => true]);
        }
    }

    private function hide(Wish|SprayGuest $item): void
    {
        $item instanceof Wish ? $item->update(['is_hidden' => true]) : $item->update(['message_hidden' => true]);
    }
}
