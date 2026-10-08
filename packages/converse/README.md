# Laravel Converse

<p align="left">
<a href="https://github.com/laravel/converse/actions/workflows/tests.yml"><img src="https://github.com/laravel/converse/actions/workflows/tests.yml/badge.svg" alt="Build Status"></a>
<a href="https://www.npmjs.com/package/@laravel/converse"><img src="https://img.shields.io/npm/dt/@laravel/converse" alt="Total Downloads"></a>
<a href="https://www.npmjs.com/package/@laravel/converse"><img src="https://img.shields.io/npm/v/@laravel/converse" alt="Latest Stable Version"></a>
<a href="https://www.npmjs.com/package/@laravel/converse"><img src="https://img.shields.io/npm/l/@laravel/converse" alt="License"></a>
</p>

- [Introduction](#introduction)
- [Installation](#installation)
- [The Store](#the-store)
- [The Composer](#the-composer)
- [The Transport](#the-transport)
- [Markdown](#markdown)
- [Anchoring The Transcript](#anchoring-the-transcript)
- [License](#license)

## Introduction

Framework-free chat state for [Laravel AI](https://github.com/laravel/ai) agents. This package holds the transcript, the streaming message, the composer draft and the transport, with no dependency on a UI framework and no DOM.

Most applications should reach for [@laravel/converse-vue](https://www.npmjs.com/package/@laravel/converse-vue) or [@laravel/converse-react](https://www.npmjs.com/package/@laravel/converse-react) instead. Both depend on this package and expose it as a composable or a hook and a `<Chat>` component. Install this one directly when you are writing an adapter for another framework, or driving a chat outside of one.

## Installation

```bash
npm install @laravel/converse
```

## The Store

`createChat` returns the store a single thread lives in. It takes a `source`, which is the payload the server rendered for the thread, and a `connection`, which is the transport a turn travels over.

```ts
import { createChat } from "@laravel/converse";

const chat = createChat({
    source: () => window.chat,
    connection,
});

const stop = chat.subscribe(() => {
    console.log(chat.getState().messages);
});

await chat.send("Hello");
```

The state carries the transcript, the status, the session and any pending approvals, and `getState` reuses the last snapshot while nothing it was built from has moved, so it may be handed straight to `useSyncExternalStore` or an equivalent. Alongside `send`, the store exposes `respond`, `approve`, `reject`, `retry`, `attach`, `sync`, `cancel`, `clearError` and `reset`. An adapter calls `mount` once its component is on the page: it follows the thread from the offset the payload names, and returns the teardown that stops reading it.

## The Composer

`createChatComposer` holds the input area's draft and sends it to a store.

```ts
import { createChatComposer } from "@laravel/converse";

const composer = createChatComposer({ chat });

composer.setDraft("Hello");
composer.submit();
```

## The Transport

A connection is an async function a turn is handed to. `connectionFor` builds the one a payload's chat runs on:

```ts
import { connectionFor, createChat } from "@laravel/converse";

const source = () => window.chat;

const chat = createChat({
    source,
    connection: connectionFor(source),
});
```

Each turn is sent as a JSON `POST` request to the payload's `endpoint`, which claims a run and answers with `{ threadId, runId, offset }`, the offset being the thread position the run's events begin after. A thread's events, every run on it included, are read through `attach` with a `GET` request to the payload's `streamEndpoint` as server-sent events, `?offset=` naming the position already read: a bounded catch-up first (`follow=0`), then reads that wait for new events (`follow=1`). Each read ends with a `converse-stream-end` event carrying `{ "reason": "up-to-date", "offset", "live" }`, where `live` says a run on the thread is still queued or running. While it is, the next read starts from that offset after a short, jittered pause; once it is not, the follow ends, so an idle page holds no connection open. A dropped connection reconnects from the last event it applied, and `cancel` stops a run on the server.

`transportFor` wraps it for an adapter: it takes a getter for `connection`, `headers`, `csrfToken` and `credentials`, and reads it at the start of every request, so a changed option reaches the next turn.

The store's `sync` method catches up on the thread from the offset already read and follows any run that is live, reusing a read already in flight, so a page may pick up turns from other tabs on its own schedule:

```ts
setInterval(() => chat.sync(), 5000);

Echo.private(`chat.${userId}`).listen("MessageSent", () => chat.sync());
```

`resumableConnection` builds the same transport from the payload, and takes the options `connectionFor` does not, such as `onOffset`, `idleAttempts` and `readIdleTimeout`.

## Markdown

`renderStreamingMarkdown` renders a partial markdown string as it arrives. An unterminated fence renders as a code block that is still growing, while unterminated emphasis stays literal asterisks until its closing marker arrives.

## Anchoring The Transcript

`createTranscriptScroll` anchors the newest prompt near the top of the transcript while the answer grows, and releases the anchor once the reader scrolls.

## License

Laravel Converse is open-sourced software licensed under the [MIT license](LICENSE.md).
