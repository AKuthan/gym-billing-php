<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Club;
use Illuminate\Console\Command;

final class IssueClubToken extends Command
{
    protected $signature = 'club:token {slug : Slug of the club} {--name=cli : Label stored with the token}';

    protected $description = 'Issue an API token for a club and print it once';

    public function handle(): int
    {
        $club = Club::query()->where('slug', $this->argument('slug'))->first();

        if ($club === null) {
            $this->error('No club with that slug.');

            return self::FAILURE;
        }

        $name = $this->option('name');
        $token = $club->createToken(is_string($name) && $name !== '' ? $name : 'cli');

        $this->info(sprintf('API token for %s (shown only once):', $club->name));
        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }
}
