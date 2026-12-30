<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Gateways\FakeOutcome;
use App\Models\Club;
use App\Models\Member;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Member>
 */
final class MemberFactory extends Factory
{
    protected $model = Member::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'club_id' => Club::factory(),
            'first_name' => $this->faker->firstName(),
            'last_name' => $this->faker->lastName(),
            // example.test can never be a real mailbox.
            'email' => $this->faker->unique()->userName().'@example.test',
            'payment_method_token' => FakeOutcome::Success->token(),
        ];
    }

    /** A member whose payments end the given way at the fake gateway. */
    public function paying(FakeOutcome $outcome): self
    {
        return $this->state(['payment_method_token' => $outcome->token()]);
    }
}
