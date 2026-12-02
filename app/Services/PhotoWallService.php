<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventPhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Photo wall: guests add photos to an event page (no account, just a name),
 * they show on the page and on the big screen, and the host can hide any.
 * Photos are resized here before going to the asset server, so a busy
 * wedding doesn't fill the storage.
 */
class PhotoWallService
{
    public const MAX_PER_EVENT = 1000;
    public const MAX_PER_GUEST = 20;
    private const MAX_EDGE = 1600;

    public function __construct(private AssetService $assets) {}

    /** The guest's device token (from X-Photo-Token), else their IP, hashed. */
    public static function uploaderKey(?string $token, ?string $ip): string
    {
        $raw = $token && strlen($token) >= 16 ? 't:' . $token : 'ip:' . $ip;

        return hash_hmac('sha256', $raw, (string) config('app.key'));
    }

    public function add(Event $event, UploadedFile $file, string $name, string $key): EventPhoto
    {
        if (!$event->photosOn()) {
            throw ValidationException::withMessages(['photo' => ['The host has switched off photo uploads for this event.']]);
        }
        if ($event->photos()->count() >= self::MAX_PER_EVENT) {
            throw ValidationException::withMessages(['photo' => ['This event’s photo wall is full.']]);
        }
        if ($event->photos()->where('uploader_key', $key)->count() >= self::MAX_PER_GUEST) {
            throw ValidationException::withMessages(['photo' => ['You’ve added ' . self::MAX_PER_GUEST . ' photos, the most for one guest. Thank you!']]);
        }

        [$resized, $width, $height] = $this->resize($file);
        try {
            $url = $this->assets->upload($resized, 'events/photos/' . $event->id);
        } finally {
            if ($resized !== $file) {
                @unlink($resized->getRealPath());
            }
        }

        return $event->photos()->create([
            'url' => $url,
            'uploader_name' => ContentFilter::clean(Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags($name))) ?: 'A guest', 60, '')),
            'uploader_key' => $key,
            'width' => $width,
            'height' => $height,
            // A guest the host blocked can still upload, but nobody sees it.
            'hidden' => ModerationService::isBlocked($event->user_id, $key),
        ]);
    }

    /**
     * Turn the right way up (phone photos carry the rotation separately) and
     * shrink to at most 1600 px on the long edge as a good-quality JPEG.
     *
     * @return array{0: UploadedFile, 1: ?int, 2: ?int}
     */
    private function resize(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        $info = @getimagesize($path);
        if (!$info || !function_exists('imagecreatefromstring')) {
            return [$file, $info[0] ?? null, $info[1] ?? null];
        }

        $img = @imagecreatefromstring((string) file_get_contents($path));
        if (!$img) {
            throw ValidationException::withMessages(['photo' => ['That file doesn’t look like a photo. Try a JPG or PNG.']]);
        }

        if (($info[2] ?? null) === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);
            $img = match ($orientation) {
                3 => imagerotate($img, 180, 0),
                6 => imagerotate($img, -90, 0),
                8 => imagerotate($img, 90, 0),
                default => $img,
            };
        }

        $w = imagesx($img);
        $h = imagesy($img);
        $scale = min(1, self::MAX_EDGE / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // PNG transparency → white
        imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);

        $tmp = tempnam(sys_get_temp_dir(), 'chp') . '.jpg';
        imagejpeg($out, $tmp, 82);
        imagedestroy($img);
        imagedestroy($out);

        return [new UploadedFile($tmp, 'photo.jpg', 'image/jpeg', null, true), $nw, $nh];
    }

    public function card(EventPhoto $p): array
    {
        return [
            'id' => $p->id,
            'url' => $p->url,
            'by' => $p->uploader_name,
            'width' => $p->width,
            'height' => $p->height,
            'hidden' => (bool) $p->hidden,
            'created_at' => $p->created_at,
        ];
    }

    /** What the event page and big screen show. */
    public function publicSummary(Event $event, int $preview = 6): array
    {
        $visible = $event->photos()->where('hidden', false);

        return [
            'enabled' => $event->photosOn(),
            'public' => (bool) $event->photos_public,
            'count' => $event->photos_public ? (clone $visible)->count() : 0,
            'guests' => $event->photos_public ? (int) (clone $visible)->distinct()->count('uploader_key') : 0,
            'preview' => $event->photos_public
                ? (clone $visible)->latest('id')->limit($preview)->get()->map(fn ($p) => $this->card($p))->values()
                : [],
        ];
    }

    public function hostSummary(Event $event): array
    {
        return [
            'enabled' => $event->photosOn(),
            'enabled_set' => $event->photos_enabled !== null,
            'public' => (bool) $event->photos_public,
            'count' => $event->photos()->count(),
            'hidden' => $event->photos()->where('hidden', true)->count(),
            'guests' => (int) $event->photos()->distinct()->count('uploader_key'),
            'max_per_event' => self::MAX_PER_EVENT,
            'max_per_guest' => self::MAX_PER_GUEST,
        ];
    }
}
