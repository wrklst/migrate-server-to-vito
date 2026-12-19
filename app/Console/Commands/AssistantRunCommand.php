<?php

namespace App\Console\Commands;

use App\Models\AssistantConversation;
use App\Services\Assistant\Runner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('assistant:run {conversation}')]
#[Description('Run one turn of a conversation with the local Claude Code; started by the web interface in the background')]
class AssistantRunCommand extends Command
{
    public function handle(Runner $runner): int
    {
        $conversation = AssistantConversation::query()->find($this->argument('conversation'));

        if ($conversation === null) {
            return self::FAILURE;
        }

        $runner->run($conversation);

        return self::SUCCESS;
    }
}
