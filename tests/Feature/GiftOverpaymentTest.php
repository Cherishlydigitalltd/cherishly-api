<?php

namespace Tests\Feature;

use App\Models\Contribution;
use App\Models\Gift;
use App\Models\GiftRegistry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Guests can't pay more than what is left on a gift the host added. */
class GiftOverpaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gateway.url' => 'https://gateway.test', 'app.frontend_url' => 'https://cherishlyng.test']);
        Http::fake(['gateway.test/api/Gateway/initialize' => fn ($request) => Http::response(['data' => [
            'paymentUrl' => 'https://checkout.test/' . $request['reference'], 'reference' => $request['reference'], 'accessCode' => 'AC',
        ]])]);
    }

    private function gift(array $data): Gift
    {
        $owner = User::create([
            'first_name' => 'Dami', 'last_name' => 'Ojo', 'email' => Str::random(6) . '@x.test',
            'password' => 'secret-pass', 'is_email_verified' => true,
        ]);
        $registry = GiftRegistry::create([
            'user_id' => $owner->id, 'name' => 'Wedding', 'share_token' => Str::random(16), 'is_public' => true, 'is_active' => true,
        ]);

        return Gift::create($data + ['registry_id' => $registry->id, 'name' => 'Dinner set', 'type' => 'physical', 'quantity' => 1]);
    }

    private function pay(Gift $gift, float $amount): TestResponse
    {
        return $this->postJson("/api/public/registries/{$gift->registry->share_token}/gifts/{$gift->id}/contribute", [
            'donor_name' => 'Funke Adeyemi', 'donor_email' => 'funke@x.test', 'amount' => $amount, 'payment_method' => 'paystack',
        ]);
    }

    public function test_guest_cannot_pay_more_than_what_is_left(): void
    {
        $gift = $this->gift(['price' => 80000, 'amount_contributed' => 50000]);

        $this->pay($gift, 80000)->assertStatus(400)->assertJsonPath('message', 'Only ₦30,000.00 is left to pay for this gift.');
        $this->pay($gift, 30000.01)->assertStatus(400);
        $this->assertSame(0, Contribution::count());
        Http::assertNothingSent();

        $this->pay($gift, 30000)->assertStatus(201);
    }

    public function test_untouched_gift_can_be_paid_in_full_but_not_over(): void
    {
        $gift = $this->gift(['price' => 80000]);

        $this->pay($gift, 80001)->assertStatus(400);
        $this->pay($gift, 80000)->assertStatus(201);
    }

    public function test_the_last_few_naira_can_be_paid(): void
    {
        $gift = $this->gift(['price' => 80000, 'amount_contributed' => 79960]);

        $this->pay($gift, 20)->assertStatus(400);
        $this->pay($gift, 40)->assertStatus(201);
    }

    public function test_fully_paid_gift_takes_no_more(): void
    {
        foreach (['physical', 'monetary'] as $type) {
            $this->pay($this->gift(['price' => 80000, 'amount_contributed' => 80000, 'type' => $type]), 500)
                ->assertStatus(400)->assertJsonPath('message', 'This gift has already been fully funded.');
        }
    }

    public function test_gift_without_a_price_has_no_limit(): void
    {
        $this->pay($this->gift(['price' => 0, 'type' => 'monetary', 'amount_contributed' => 5000]), 20000)->assertStatus(201);
    }
}
