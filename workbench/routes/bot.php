<?php

use Laravel\Converse\Facades\Converse;
use Workbench\App\Ai\KnowledgeAgent;
use Workbench\App\Bots\KnowledgeBot;

Converse::bot('knowledge', KnowledgeBot::class)->connection('slack', 'telegram', 'whatsapp');

if (config('converse.demo.agent', false)) {
    Converse::agent('knowledge-agent', KnowledgeAgent::class)->connection('slack', 'telegram', 'whatsapp');
}
