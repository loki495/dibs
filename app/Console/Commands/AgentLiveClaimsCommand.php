<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ListLiveTodoClaims;
use Illuminate\Console\Command;

class AgentLiveClaimsCommand extends Command
{
    protected $signature = 'todo:agent:live-claims';

    protected $description = 'List all live claims and their task and parent details as JSON';

    public function handle(ListLiveTodoClaims $claims): int
    {
        $this->line(json_encode($claims->handle(), JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
