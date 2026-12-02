<?php

namespace Tests\Feature;

use App\Models\ContentReport;
use App\Models\Event;
use App\Models\MemoryWall;
use App\Models\SprayGuest;
use App\Models\User;
use App\Models\Wish;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * App Store Guideline 1.2: guest content is filtered, and hosts can report
 * or block it. Reported content disappears at once and our team is emailed.
 */
class ModerationTest extends TestCase
{
    use RefreshDatabase;

    private User $host;
    private MemoryWall $wall;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array', 'app.alert_email' => 'alerts@x.test']);
        $this->host = $this->user('tolu@x.test');
        $this->wall = MemoryWall::create([
            'user_id' => $this->host->id, 'title' => "Tolu's 30th", 'is_active' => true,
        ]);
    }

    private function user(string $email): User
    {
        return User::create([
            'first_name' => 'Tolu', 'last_name' => 'Bello', 'email' => $email,
            'password' => 'secret-pass', 'is_email_verified' => true,
        ]);
    }

    private function wish(string $message, string $device = 'device-token-aaaaaaaa', string $name = 'Kunle'): int
    {
        return $this->withHeader('X-Photo-Token', $device)
            ->postJson("/api/public/walls/{$this->wall->share_token}/wishes", ['name' => $name, 'message' => $message])
            ->assertCreated()->json('data.id');
    }

    public function test_offensive_words_are_masked(): void
    {
        $id = $this->wish('Happy birthday you mumu, have a fucking great day', 'device-token-aaaaaaaa', 'Big shit');
        $wish = Wish::find($id);
        $this->assertSame('Happy birthday you m***, have a f****** great day', $wish->message);
        $this->assertSame('Big s***', $wish->name);
    }

    public function test_report_hides_the_wish_and_emails_the_team(): void
    {
        $id = $this->wish('Something nasty');
        Sanctum::actingAs($this->host);

        $this->postJson('/api/content/report', ['type' => 'wish', 'id' => $id, 'reason' => 'abusive', 'details' => 'Not nice'])
            ->assertOk();

        $this->assertTrue(Wish::find($id)->is_hidden);
        $this->assertSame(1, ContentReport::where('content_id', $id)->where('reason', 'abusive')->count());
        $this->getJson("/api/walls/{$this->wall->id}/wishes")->assertJsonCount(0, 'data.data');
        $this->getJson("/api/public/walls/{$this->wall->share_token}/wishes")->assertJsonCount(0, 'data.data');

        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('Content report', $sent[0]->getOriginalMessage()->getSubject());
    }

    public function test_block_hides_everything_from_that_guest_now_and_later(): void
    {
        $first = $this->wish('Rude one', 'device-token-bbbbbbbb');
        $second = $this->wish('Rude two', 'device-token-bbbbbbbb');
        $other = $this->wish('Lovely wishes!', 'device-token-cccccccc', 'Ada');
        Sanctum::actingAs($this->host);

        $this->postJson('/api/content/block', ['type' => 'wish', 'id' => $first])->assertOk();

        $this->assertTrue(Wish::find($second)->is_hidden);
        $this->assertFalse(Wish::find($other)->is_hidden);

        // They can still post, but nobody sees it.
        $later = $this->wish('Rude three', 'device-token-bbbbbbbb');
        $this->assertTrue(Wish::find($later)->is_hidden);
        $this->getJson("/api/public/walls/{$this->wall->share_token}/wishes")->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.message', 'Lovely wishes!');
    }

    public function test_spray_messages_can_be_reported_and_blocked(): void
    {
        $event = Event::create(['user_id' => $this->host->id, 'title' => 'Wedding', 'share_token' => Str::random(16)]);
        $guest = SprayGuest::create([
            'event_id' => $event->id, 'token' => Str::random(48), 'display_name' => 'Troll',
            'message' => 'Bad words', 'email' => 'troll@x.test',
        ]);
        Sanctum::actingAs($this->host);

        $this->postJson('/api/content/block', ['type' => 'spray_message', 'id' => $guest->id])->assertOk();
        $this->assertTrue($guest->fresh()->message_hidden);

        $again = SprayGuest::create([
            'event_id' => $event->id, 'token' => Str::random(48), 'display_name' => 'Troll',
            'message' => 'Still bad', 'email' => 'TROLL@x.test',
        ]);
        $this->postJson('/api/content/report', ['type' => 'spray_message', 'id' => $again->id, 'reason' => 'spam'])->assertOk();
        $this->assertTrue($again->fresh()->message_hidden);
    }

    public function test_only_the_host_can_report_or_block(): void
    {
        $id = $this->wish('Hello');
        Sanctum::actingAs($this->user('someone@x.test'));

        $this->postJson('/api/content/report', ['type' => 'wish', 'id' => $id, 'reason' => 'spam'])->assertNotFound();
        $this->postJson('/api/content/block', ['type' => 'wish', 'id' => $id])->assertNotFound();
        $this->assertFalse(Wish::find($id)->is_hidden);
    }
}
