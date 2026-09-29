<?php

declare(strict_types=1);

use Laravel\Converse\Attachments\UploadPolicy;

it('denies media types outside the allow-list', function (): void {
    $policy = new UploadPolicy(1000, 5, ['image/png', 'application/pdf']);

    expect($policy->allows('image/png'))->toBeTrue()
        ->and($policy->allows('application/pdf'))->toBeTrue()
        ->and($policy->allows('image/svg+xml'))->toBeFalse()
        ->and($policy->allows('text/html'))->toBeFalse()
        ->and($policy->allows(null))->toBeFalse()
        ->and($policy->allows(''))->toBeFalse();
});

it('supports subtype wildcards without allowing everything', function (): void {
    $policy = new UploadPolicy(1000, 5, ['image/*']);

    expect($policy->allows('image/png'))->toBeTrue()
        ->and($policy->allows('IMAGE/JPEG'))->toBeTrue()
        ->and($policy->allows('text/html'))->toBeFalse();
});

it('ignores media type parameters', function (): void {
    expect(new UploadPolicy(1000, 5, ['audio/ogg'])->allows('audio/ogg; codecs=opus'))->toBeTrue();
});

it('treats an empty allow-list, a zero size, and a zero count as disabled', function (): void {
    expect(new UploadPolicy(1000, 5, [])->isDisabled())->toBeTrue()
        ->and(new UploadPolicy(0, 5, ['*'])->isDisabled())->toBeTrue()
        ->and(new UploadPolicy(1000, 0, ['*'])->isDisabled())->toBeTrue()
        ->and(new UploadPolicy(1000, 5, ['*'])->isDisabled())->toBeFalse();
});

it('permits sizes up to the maximum', function (): void {
    $policy = new UploadPolicy(10, 5, ['*']);

    expect($policy->permits(10))->toBeTrue()
        ->and($policy->permits(11))->toBeFalse();
});

it('ships an allow-list of images and documents only', function (): void {
    $policy = UploadPolicy::fromConfig();

    expect($policy->allows('image/png'))->toBeTrue()
        ->and($policy->allows('application/pdf'))->toBeTrue()
        ->and($policy->allows('audio/ogg'))->toBeFalse()
        ->and($policy->allows('audio/mpeg'))->toBeFalse()
        ->and($policy->allows('video/mp4'))->toBeFalse();
});

it('reads its defaults from the configuration', function (): void {
    config()->set('converse.attachments.max_bytes', 42);
    config()->set('converse.attachments.max_files', 3);
    config()->set('converse.attachments.mime_types', ['text/plain', 7]);

    $policy = UploadPolicy::fromConfig();

    expect($policy->maxBytes())->toBe(42)
        ->and($policy->maxFiles())->toBe(3)
        ->and($policy->allows('text/plain'))->toBeTrue()
        ->and($policy->allows('image/png'))->toBeFalse();
});
