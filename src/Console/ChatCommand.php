<?php

declare(strict_types=1);

namespace Laravel\Converse\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Converse\AgentBot;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command as BotCommand;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Drivers\Terminal\Screen;
use Laravel\Converse\Drivers\Terminal\TerminalAction;
use Laravel\Converse\Drivers\Terminal\TerminalDriver;
use Laravel\Converse\Drivers\Terminal\TerminalOutput;
use Laravel\Converse\Drivers\Terminal\TerminalRenderer;
use Laravel\Converse\Exceptions\ConverseException;
use Throwable;

use function Laravel\Prompts\select;
use function Laravel\Prompts\text;
use function Laravel\Prompts\title;

#[Signature('converse:chat {bot? : The bot to talk to, optional when a single bot is registered}
                          {prompt? : Send a single message, print the reply, and leave}
                          {--connection=terminal : The connection to talk through}')]
#[Description('Talk to one of your bots from the terminal')]
class ChatCommand extends Command
{
    /** @var array<int, string> */
    protected const array PARTING = ['exit', 'quit'];

    protected const int KEEP_TALKING = -1;

    protected TerminalOutput $screen;

    public function handle(BotRegistrar $registrar): int
    {
        $bot = $this->argument('bot') ?? $this->onlyBot($registrar);
        $connection = (string) $this->option('connection');

        if (! is_string($bot)) {
            $this->components->error('Pass the bot to talk to: ['.$registrar->bots()->keys()->implode(', ').'].');

            return static::FAILURE;
        }

        try {
            $driver = $registrar->connection($connection, $bot);
        } catch (ConverseException $converseException) {
            $this->components->error($converseException->getMessage());

            return static::FAILURE;
        }

        if (! $driver instanceof TerminalDriver) {
            $this->components->error("Connection [{$connection}] does not use the [terminal] driver.");

            return static::FAILURE;
        }

        $this->laravel->instance(TerminalOutput::class, $this->screen = new TerminalOutput($this->output));

        config(['converse.queue.connection' => 'sync']);

        $prompt = $this->argument('prompt');

        if (! is_string($prompt) && ! $this->interactive()) {
            $this->components->error('Pass a prompt to preview a single message, or run this command in an interactive terminal.');

            return static::FAILURE;
        }

        $this->open($registrar->get($bot), is_string($prompt));

        if (is_string($prompt)) {
            $this->say($prompt);

            $this->deliver($registrar, $bot, $this->decode($driver, ['text' => $prompt]));

            return static::SUCCESS;
        }

        while (($event = $this->event($driver)) !== null) {
            $this->deliver($registrar, $bot, $event);
        }

        return static::SUCCESS;
    }

    protected function onlyBot(BotRegistrar $registrar): ?string
    {
        $bots = $registrar->bots();

        return $bots->count() === 1 ? (string) $bots->keys()->first() : null;
    }

    protected function interactive(): bool
    {
        return $this->input->isInteractive()
            && ($this->laravel->runningUnitTests() || (defined('STDIN') && stream_isatty(STDIN)));
    }

    protected function open(Bot $bot, bool $preview): void
    {
        if (! $preview) {
            title("converse · {$bot->name()}");
        }

        $this->screen->render(Screen::header(
            $bot->name(),
            ($bot instanceof AgentBot ? 'agent' : 'handler').' · '.$bot->connectionsWithTerminal()->implode(', '),
            $preview
                ? 'Previewing a single message.'
                : 'Type a message, /command for a command, or exit to leave.',
            $this->screen->width(),
        ));
    }

    protected function say(string $prompt): void
    {
        $this->turn(TerminalDriver::USER, '', $prompt);
    }

    protected function deliver(BotRegistrar $registrar, string $bot, Message|Action|BotCommand $event): void
    {
        try {
            $registrar->incoming($bot, $event);
        } catch (Throwable $throwable) {
            $this->turn('error', 'text-red', $throwable->getMessage());
        }
    }

    protected function turn(string $label, string $classes, string $body): void
    {
        $width = $this->screen->width();

        $this->screen->render(Screen::turn($label, $classes, TerminalRenderer::render($body, $width), $width));
    }

    protected function event(TerminalDriver $driver): Message|Action|BotCommand|null
    {
        $chosen = $this->chosen($driver);

        if ($chosen instanceof TerminalAction && $chosen->id() !== null) {
            return $this->decode($driver, ['action' => ['id' => $chosen->id(), 'value' => $chosen->value()]]);
        }

        $text = $this->read();

        return in_array(Str::lower(Str::trim($text)), static::PARTING, true)
            ? null
            : $this->decode($driver, ['text' => $text]);
    }

    protected function chosen(TerminalDriver $driver): ?TerminalAction
    {
        $actions = $driver->actions();

        if ($actions->isEmpty()) {
            return null;
        }

        $driver->forgetActions();

        return $this->choose($actions);
    }

    /** @param  Collection<int, TerminalAction>  $actions */
    protected function choose(Collection $actions): ?TerminalAction
    {
        $chosen = $actions->get((int) select(
            label: 'Choose an action',
            options: $actions
                ->mapWithKeys(fn (TerminalAction $action, int $index): array => [$index => $action->label()])
                ->prepend('Keep talking', static::KEEP_TALKING)
                ->all(),
            hint: 'The bot is waiting on one of its own buttons.',
        ));

        if (! $chosen instanceof TerminalAction) {
            return null;
        }

        if ($chosen->url() !== null) {
            $this->screen->render(Screen::status("That button opens {$chosen->url()}."));

            return null;
        }

        return $chosen;
    }

    protected function read(): string
    {
        return text(
            label: 'You',
            placeholder: 'Ask something, or start with a slash to run a command',
            required: true,
            hint: 'Type exit to leave.',
        );
    }

    /** @param  array<string, mixed>  $payload */
    protected function decode(TerminalDriver $driver, array $payload): Message|Action|BotCommand
    {
        return collect($driver->events($payload))->firstOrFail();
    }
}
