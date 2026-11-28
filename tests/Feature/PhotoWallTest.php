<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventPhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Photo wall: on for every event page (off for burials unless switched on),
 * guests add photos with just a name, the host hides any, the screen shows them.
 */
class PhotoWallTest extends TestCase
{
    use RefreshDatabase;

    private User $host;
    private Event $event;
    private int $uploads = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.assets.url' => 'https://assets.test', 'services.assets.key' => 'k']);
        Http::fake([
            'assets.test/upload' => function () {
                $this->uploads++;
                return Http::response(['status' => true, 'data' => ['url' => 'https://assets.test/uploads/p' . $this->uploads . '.jpg']]);
            },
            'assets.test/uploads/*' => Http::response('jpeg-bytes'),
        ]);
        $this->host = User::create([
            'first_name' => 'Tolu', 'last_name' => 'Bello', 'email' => 'tolu@x.test',
            'password' => 'secret-pass', 'is_email_verified' => true,
        ]);
        $this->event = Event::create([
            'user_id' => $this->host->id, 'title' => "Mama Adunni's 70th", 'share_token' => Str::random(16),
            'slug' => 'mama-adunni-70', 'is_active' => true, 'event_type' => 'birthday',
        ]);
    }

    private function upload(array $extra = [], ?UploadedFile $file = null, string $token = 'device-token-aaaaaaaa')
    {
        return $this->withHeader('X-Photo-Token', $token)->post('/api/public/e/mama-adunni-70/photos', $extra + [
            'photo' => $file ?? UploadedFile::fake()->image('party.jpg', 800, 600),
            'name' => 'Aunty Bisi',
        ], ['Accept' => 'application/json']);
    }

    public function test_guests_add_photos_and_they_show_on_the_page_and_screen(): void
    {
        $this->getJson('/api/public/e/mama-adunni-70')->assertOk()->assertJsonPath('data.photos.enabled', true)->assertJsonPath('data.photos.count', 0);

        $this->upload()->assertCreated()->assertJsonPath('data.photo.by', 'Aunty Bisi');
        $this->upload(['name' => 'Tobi'], null, 'device-token-bbbbbbbb')->assertCreated();

        $this->getJson('/api/public/e/mama-adunni-70')
            ->assertJsonPath('data.photos.count', 2)
            ->assertJsonPath('data.photos.guests', 2)
            ->assertJsonPath('data.photos.preview.0.by', 'Tobi');

        $this->withHeader('X-Photo-Token', 'device-token-aaaaaaaa')->getJson('/api/public/e/mama-adunni-70/photos')->assertOk()
            ->assertJsonCount(2, 'data.photos')
            ->assertJsonPath('data.mine', 1)
            ->assertJsonMissingPath('data.photos.0.uploader_key');

        $first = $this->getJson('/api/public/e/mama-adunni-70/photos/screen')->assertOk()->assertJsonCount(2, 'data.photos');
        $last = $first->json('data.photos.1.id');
        $this->upload(['name' => 'Kemi'], null, 'device-token-cccccccc');
        $this->getJson("/api/public/e/mama-adunni-70/photos/screen?after={$last}")->assertJsonCount(1, 'data.photos')->assertJsonPath('data.photos.0.by', 'Kemi');
    }

    public function test_big_photos_are_resized_before_upload(): void
    {
        $this->upload([], UploadedFile::fake()->image('big.jpg', 4000, 3000))->assertCreated()
            ->assertJsonPath('data.photo.width', 1600)
            ->assertJsonPath('data.photo.height', 1200);
    }

    public function test_one_guest_can_add_twenty(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->upload([], UploadedFile::fake()->image("p{$i}.jpg", 40, 30))->assertCreated();
        }
        $this->upload([], UploadedFile::fake()->image('p21.jpg', 40, 30))->assertStatus(422)->assertJsonStructure(['errors' => ['photo']]);
        $this->upload([], UploadedFile::fake()->image('other.jpg', 40, 30), 'another-device-token-1')->assertCreated();
    }

    public function test_not_a_photo_and_missing_name_are_refused(): void
    {
        $this->upload([], UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))->assertStatus(422);
        $this->upload(['name' => ''])->assertStatus(422)->assertJsonStructure(['errors' => ['name']]);
    }

    public function test_burial_pages_start_switched_off(): void
    {
        $this->event->update(['event_type' => 'burial']);
        $this->getJson('/api/public/e/mama-adunni-70')->assertJsonPath('data.photos.enabled', false);
        $this->upload()->assertStatus(422);

        Sanctum::actingAs($this->host);
        $this->putJson("/api/events/{$this->event->id}/photos", ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
        $this->upload()->assertCreated();
    }

    public function test_host_hides_photos_switches_off_and_downloads(): void
    {
        $this->upload();
        $this->upload(['name' => 'Tobi'], null, 'device-token-bbbbbbbb');
        $photo = EventPhoto::where('uploader_name', 'Aunty Bisi')->first();

        Sanctum::actingAs($this->host);
        $this->putJson("/api/events/{$this->event->id}/photos/{$photo->id}", ['hidden' => true])->assertOk();
        $this->getJson("/api/events/{$this->event->id}/photos")->assertOk()
            ->assertJsonPath('data.count', 2)->assertJsonPath('data.hidden', 1)->assertJsonCount(2, 'data.photos')
            ->assertJsonPath('data.zip_parts', 1);

        $this->getJson('/api/public/e/mama-adunni-70/photos')->assertJsonCount(1, 'data.photos');
        $this->getJson('/api/public/e/mama-adunni-70/photos/screen')->assertJsonCount(1, 'data.photos')
            ->assertJsonPath('data.hidden_ids.0', $photo->id);

        $res = $this->get("/api/events/{$this->event->id}/photos/download");
        $res->assertOk();
        $this->assertStringContainsString('zip', $res->headers->get('content-type'));

        // Album hidden from the page; uploads off.
        $this->putJson("/api/events/{$this->event->id}/photos", ['public' => false, 'enabled' => false])->assertOk();
        $this->getJson('/api/public/e/mama-adunni-70/photos')->assertJsonCount(0, 'data.photos')->assertJsonPath('data.count', 0);
        $this->upload()->assertStatus(422);
    }

    public function test_other_users_cant_manage_photos(): void
    {
        $this->upload();
        $photo = EventPhoto::first();
        Sanctum::actingAs(User::create([
            'first_name' => 'Ola', 'last_name' => 'X', 'email' => 'ola@x.test', 'password' => 'secret-pass', 'is_email_verified' => true,
        ]));
        $this->getJson("/api/events/{$this->event->id}/photos")->assertForbidden();
        $this->putJson("/api/events/{$this->event->id}/photos/{$photo->id}", ['hidden' => true])->assertForbidden();
        $this->get("/api/events/{$this->event->id}/photos/download")->assertForbidden();
        $this->getJson('/api/public/e/no-such-event/photos')->assertNotFound();
    }
}
