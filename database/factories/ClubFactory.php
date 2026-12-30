<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Currency;
use App\Models\Club;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Club>
 */
final class ClubFactory extends Factory
{
    protected $model = Club::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = 'Demo Club '.$this->faker->unique()->streetName();

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'currency' => Currency::EUR,
            'vat_rate_bps' => 2000,
        ];
    }
}
