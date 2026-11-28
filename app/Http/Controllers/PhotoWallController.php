<?php

namespace App\Http\Controllers;

use App\Helpers\ApiResponse;
use App\Models\Event;
use App\Models\EventPhoto;
use App\Services\PhotoWallService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Photo wall on event pages. Guests: /e/<slug>/photos (no account).
 * The venue's screen: /e/<slug>/photos/screen. The host: their dashboard.
 */
class PhotoWallController extends Controller
{
    use AuthorizesRequests;

    /** Photos per "Download all" zip, so a big wedding comes in parts. */
    private const ZIP_PART = 150;

    public function __construct(private PhotoWallService $photos) {}

    /* ── Guests ───────────────────────────────────── */

    /** GET /public/e/{slug}/photos?before=<id> — the album, newest first. */
    public function index(Request $request, string $slug): JsonResponse
    {
        $event = $this->published($slug);
        $summary = $this->photos->publicSummary($event, 0);

        $items = [];
        $hasMore = false;
        if ($event->photos_public) {
            $q = $event->photos()->where('hidden', false)->latest('id');
            if ($before = (int) $request->query('before')) {
                $q->where('id', '<', $before);
            }
            $rows = $q->limit(61)->get();
            $hasMore = $rows->count() > 60;
            $items = $rows->take(60)->map(fn ($p) => $this->photos->card($p))->values();
        }

        return ApiResponse::success('Photos.', $summary + [
            'title' => $event->title,
            'photos' => $items,
            'has_more' => $hasMore,
            'mine' => $event->photos()->where('uploader_key', $this->key($request))->count(),
            'max_per_guest' => PhotoWallService::MAX_PER_GUEST,
        ]);
    }

    /** POST /public/e/{slug}/photos (multipart: photo, name) */
    public function store(Request $request, string $slug): JsonResponse
    {
        $event = $this->published($slug);
        $data = $request->validate([
            'photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp,heic,heif', 'max:15360'],
            'name' => ['required', 'string', 'max:60'],
        ], [
            'photo.image' => 'That file isn’t a photo. Try a JPG or PNG.',
            'photo.max' => 'That photo is too large. Try one under 15 MB.',
            'name.required' => 'Enter your name so the family knows who shared it.',
        ]);

        try {
            $photo = $this->photos->add($event, $request->file('photo'), $data['name'], $this->key($request));
        } catch (\RuntimeException $e) {
            return ApiResponse::error('That photo didn’t upload. Check your connection and try again.', null, 502);
        }

        return ApiResponse::success('Photo added.', ['photo' => $this->photos->card($photo)], 201);
    }

    /** GET /public/e/{slug}/photos/screen?after=<id> — what the venue's screen shows. */
    public function screen(Request $request, string $slug): JsonResponse
    {
        $event = $this->published($slug);
        $after = (int) $request->query('after');
        $visible = $event->photos()->where('hidden', false);

        $fresh = $after > 0
            ? (clone $visible)->where('id', '>', $after)->orderBy('id')->limit(30)->get()
            : (clone $visible)->latest('id')->limit(30)->get()->reverse()->values();

        return ApiResponse::success('Screen.', [
            'title' => $event->title,
            'slug' => $event->slug,
            'enabled' => $event->photosOn(),
            'count' => (clone $visible)->count(),
            'guests' => (int) (clone $visible)->distinct()->count('uploader_key'),
            'photos' => $fresh->map(fn ($p) => $this->photos->card($p))->values(),
            // Lets the screen drop photos the host hid since it loaded them.
            'hidden_ids' => $event->photos()->where('hidden', true)->latest('updated_at')->limit(200)->pluck('id'),
        ]);
    }

    /* ── The host ─────────────────────────────────── */

    /** GET /events/{event}/photos?page= */
    public function hostIndex(Request $request, Event $event): JsonResponse
    {
        $this->authorize('view', $event);
        $p = $event->photos()->latest('id')->paginate(60);

        return ApiResponse::success('Photos.', $this->photos->hostSummary($event) + [
            'slug' => $event->slug,
            'title' => $event->title,
            'photos' => collect($p->items())->map(fn ($x) => $this->photos->card($x))->values(),
            'current_page' => $p->currentPage(),
            'last_page' => $p->lastPage(),
            'zip_parts' => (int) ceil($event->photos()->where('hidden', false)->count() / self::ZIP_PART),
        ]);
    }

    /** PUT /events/{event}/photos {enabled?, public?} */
    public function hostUpdate(Request $request, Event $event): JsonResponse
    {
        $this->authorize('update', $event);
        $data = $request->validate(['enabled' => ['sometimes', 'boolean'], 'public' => ['sometimes', 'boolean']]);
        if (array_key_exists('enabled', $data)) {
            $event->photos_enabled = $data['enabled'];
        }
        if (array_key_exists('public', $data)) {
            $event->photos_public = $data['public'];
        }
        $event->save();

        return ApiResponse::success('Photo settings saved.', $this->photos->hostSummary($event->fresh()));
    }

    /** PUT /events/{event}/photos/{photo} {hidden} */
    public function hostHide(Request $request, Event $event, EventPhoto $photo): JsonResponse
    {
        $this->authorize('update', $event);
        abort_unless($photo->event_id === $event->id, 404);
        $photo->update(['hidden' => (bool) $request->validate(['hidden' => ['required', 'boolean']])['hidden']]);

        return ApiResponse::success($photo->hidden ? 'Photo hidden.' : 'Photo shown again.', ['photo' => $this->photos->card($photo)]);
    }

    /** GET /events/{event}/photos/download?part=1 — a zip of the photos guests can see. */
    public function download(Request $request, Event $event): BinaryFileResponse|JsonResponse
    {
        $this->authorize('view', $event);
        $part = max(1, (int) $request->query('part', 1));
        $photos = $event->photos()->where('hidden', false)->orderBy('id')
            ->skip(($part - 1) * self::ZIP_PART)->take(self::ZIP_PART)->get();
        if ($photos->isEmpty()) {
            return ApiResponse::notFound('No photos to download.');
        }

        @set_time_limit(300);
        $zipPath = tempnam(sys_get_temp_dir(), 'chz') . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($photos as $i => $p) {
            try {
                $res = Http::timeout(20)->get($p->url);
                if ($res->successful()) {
                    $who = Str::slug($p->uploader_name) ?: 'guest';
                    $zip->addFromString(sprintf('%04d-%s.jpg', ($part - 1) * self::ZIP_PART + $i + 1, $who), $res->body());
                }
            } catch (\Throwable) {
                // Skip a photo the asset server can't give back; the rest still download.
            }
        }
        $zip->close();

        $name = (Str::slug($event->title) ?: 'event') . '-photos' . ($part > 1 ? "-part-{$part}" : '') . '.zip';

        return response()->download($zipPath, $name, ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /* ── Helpers ──────────────────────────────────── */

    private function published(string $slug): Event
    {
        $event = Event::where('slug', Str::slug($slug))->where('is_active', true)->first();
        abort_unless($event, 404, 'Event not found.');

        return $event;
    }

    private function key(Request $request): string
    {
        return PhotoWallService::uploaderKey($request->header('X-Photo-Token'), $request->ip());
    }
}
