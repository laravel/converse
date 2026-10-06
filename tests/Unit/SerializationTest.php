<?php

declare(strict_types=1);

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

it('serializes every property it holds', function (Arrayable&JsonSerializable $object, array $aliases, array $withheld): void {
    $properties = collect(new ReflectionClass($object)->getProperties(ReflectionProperty::IS_PROTECTED))
        ->reject(fn (ReflectionProperty $property): bool => $property->isStatic())
        ->map(fn (ReflectionProperty $property): string => $aliases[$property->getName()] ?? Str::snake($property->getName()))
        ->reject(fn (string $key): bool => in_array($key, $withheld, true))
        ->sort()
        ->values()
        ->all();

    expect(collect(array_keys($object->toArray()))->sort()->values()->all())->toBe($properties);
})->with([
    'user' => [new User('U1', 'Uma', 'uma', true, true), [], []],
    'thread' => [new Thread('fake', 'C1', 'T1', new User('U1'), true, 'demo'), [], []],
    'sent message' => [new SentMessage(new Thread('fake', 'C1'), '10', ['ok' => true]), ['thread' => 'thread_id'], []],
    'message' => [Message::make(new Thread('fake', 'C1'), 'Hi', new User('U1'), new DateTimeImmutable), ['thread' => 'thread_id'], []],
    'attachment' => [Attachment::fromContents('bytes', 'a.txt'), [], ['contents']],
]);
