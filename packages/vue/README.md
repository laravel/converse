# Laravel Converse for Vue

<p align="left">
<a href="https://github.com/laravel/converse/actions/workflows/tests.yml"><img src="https://github.com/laravel/converse/actions/workflows/tests.yml/badge.svg" alt="Build Status"></a>
<a href="https://www.npmjs.com/package/@laravel/converse-vue"><img src="https://img.shields.io/npm/dt/@laravel/converse-vue" alt="Total Downloads"></a>
<a href="https://www.npmjs.com/package/@laravel/converse-vue"><img src="https://img.shields.io/npm/v/@laravel/converse-vue" alt="Latest Stable Version"></a>
<a href="https://www.npmjs.com/package/@laravel/converse-vue"><img src="https://img.shields.io/npm/l/@laravel/converse-vue" alt="License"></a>
</p>

- [Introduction](#introduction)
- [Installation](#installation)
- [Chatting With An Agent](#chatting-with-an-agent)
- [The `<Chat>` Component](#the-chat-component)
- [The `useChat` Composable](#the-usechat-composable)
- [Status](#status)
- [Messages](#messages)
- [Sending](#sending)
- [Approvals](#approvals)
- [Errors](#errors)
- [Inertia](#inertia)
- [The Composer](#the-composer)
- [Anchoring The Transcript](#anchoring-the-transcript)
- [Waiting For A Turn](#waiting-for-a-turn)
- [Markdown](#markdown)
- [Syncing Other Tabs](#syncing-other-tabs)
- [The Transport](#the-transport)
- [License](#license)

## Introduction

Easily build chat interfaces for [Laravel AI](https://github.com/laravel/ai) agents in your Vue application.

> [!WARNING]
> This is an early preview, not a finished package. It is not in its final form: names, props, options, and the shape of the payload will change, and they will change without a deprecation path or a migration guide. Do not build anything on it that you are not prepared to rewrite.

## Installation

```bash
npm install @laravel/converse-vue
```

Requires Vue 3.5 or later.

## Chatting With An Agent

Laravel Converse manages the client-side state for a conversation with a Converse bot. It tracks messages, streamed responses, pending approvals, queued prompts, and errors while you render the interface.

Your Laravel application stores the thread. Each message is sent as a JSON `POST` request that claims a run for the thread, and the thread's AG-UI events, every turn on it included, are read from one stream that every open tab follows and a reloaded page picks back up.

To get started, pass the chat payload returned by your controller to the `<Chat>` component:

```vue
<script setup lang="ts">
import { Chat } from "@laravel/converse-vue";
import type { ChatPayload } from "@laravel/converse-vue";

defineProps<{ chat: ChatPayload }>();
</script>

<template>
    <Chat :chat v-slot="{ messages, send, status }">
        <div v-for="message in messages" :key="message.id">
            <strong>{{ message.role }}</strong>
            <p>{{ message.content }}</p>
        </div>

        <button :disabled="status !== 'ready'" @click="send('Hello!')">
            Send
        </button>
    </Chat>
</template>
```

On the server, [Laravel Converse](https://github.com/laravel/converse) registers the bot on a web connection and renders the payload:

```php
// routes/bot.php
use App\Ai\Agents\Assistant;
use Laravel\Converse\Facades\Converse;

Converse::agent('assistant', Assistant::class)->connection('web');
```

The agent must use Laravel AI's `RemembersConversations` trait, since the browser transcript is read back from the agent's stored conversation. Converse throws an `InvalidBotException` on the first web turn when the agent does not remember its conversations.

```php
// routes/web.php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Converse\Facades\Converse;

Route::get('/chat', fn (Request $request) => Inertia::render('Chat', [
    'chat' => Converse::chat('assistant', new: $request->session()->has('new_conversation')),
]))->middleware('auth')->name('chat');

Route::post('/chat/new', fn () => to_route('chat')->with('new_conversation', true))
    ->middleware('auth')
    ->name('chat.new');
```

Binding the bot to the `web` connection registers three routes for it: one where each turn is sent, one that streams the thread's events from a given offset, and one that cancels a run. The `Converse::chat` method renders the payload for the signed in user, continuing their most recent conversation with the bot, or starting a new one when `new` is true, and pointing the payload at those routes.

A "New conversation" button posts to `/chat/new`, which flashes `new_conversation` to the session and redirects back, so `new` is true for exactly one render. There is no query parameter to clean up afterwards, and a reload continues the conversation that was just started instead of starting another one. You should use Inertia's `<Form>` for the button, so the visit may [reset the paged transcript](#inertia):

```vue
<Form action="/chat/new" method="post" :options="{ reset: ['chat.messages'] }">
    <button type="submit">New conversation</button>
</Form>
```

The routes run through the middleware of the connection in `config/converse.php`, so you should place the page route behind the same guard. Handler bots registered with `Converse::bot()` work the same way.

## The `<Chat>` Component

The `<Chat>` component takes the chat payload and hands you the thread in its default slot. Every option `useChat` accepts, except `onSessionChange`, is also a prop, so a page rarely needs to reach for the composable just to pass a single callback:

```ts
type ChatProps = {
    chat: ChatSource;

    // Forwarded to `useChat`
    connection?: ChatConnection;
    history?: ChatMessage[];
    queue?: "queue" | "drop" | "interrupt";
    headers?: Record<string, string>;
    csrfToken?: string;
    credentials?: RequestCredentials;
    onEvent?: (event: AgUiEvent) => void;
    onFinish?: (message: ChatMessage) => void;
    onError?: (error: Error) => void;

    // The component's own
    anchorPrompts?: boolean;
    hasPrevious?: boolean;
    loadPrevious?: () => void;
};
```

Every prop is read fresh: `queue` each time a message arrives while the thread is busy, so it may change at runtime; the transport props (`connection`, `headers`, `csrfToken`, and `credentials`) at the start of every request, so a changed header reaches the next turn; and `history` on every render, falling back to the payload's transcript while it is absent.

```vue
<Chat :chat :on-error="report" v-slot="{ messages, send, status }">
    <!-- ... -->
</Chat>
```

The `anchorPrompts` prop scrolls each new prompt to the top of the transcript and holds it there. It defaults to `true`. You may turn it off for a chat in a sidebar, where reserving a viewport of room under the prompt is worse than leaving the scroll alone. The `hasPrevious` and `loadPrevious` props are passed straight through to the slot, for a page driving pagination itself rather than nesting `<InfiniteScroll>`.

A template ref reaches the chat from the script, such as from a timer, with the slot's values already unwrapped:

```vue
<script setup lang="ts">
import { useTemplateRef } from "vue";

const thread = useTemplateRef("thread");
</script>

<template>
    <Chat ref="thread" :chat v-slot="{ messages }">
        <!-- ... -->
    </Chat>

    <button @click="thread?.sync()">Check for new messages</button>
</template>
```

## The `useChat` Composable

The `<Chat>` component is `useChat` plus the composer and the transcript anchor, already wired together. You may use the composable directly when you want to own that wiring:

```vue
<script setup lang="ts">
import { useChat } from "@laravel/converse-vue";
import type { ChatPayload } from "@laravel/converse-vue";

const props = defineProps<{ chat: ChatPayload }>();

const { messages, send, status } = useChat(() => props.chat);
</script>
```

You should pass a getter when the payload comes from props. Partial reloads and prepended pages of older messages will then update the transcript without remounting the component.

The second argument given to `useChat` is an options object:

```ts
type UseChatOptions = {
    connection?: MaybeRef<ChatConnection | undefined>;
    history?: MaybeRefOrGetter<ChatMessage[] | undefined>;
    queue?: MaybeRefOrGetter<"queue" | "drop" | "interrupt" | undefined>;
    headers?: MaybeRefOrGetter<Record<string, string> | undefined>;
    csrfToken?: MaybeRefOrGetter<string | undefined>;
    credentials?: MaybeRefOrGetter<RequestCredentials | undefined>;
    onEvent?: (event: AgUiEvent) => void;
    onFinish?: (message: ChatMessage) => void;
    onError?: (error: Error) => void;
    onSessionChange?: (session: ChatSession | null) => void;
};
```

Every option except the callbacks may be a plain value, a ref, or a getter, and `connection` a value or a ref. The `history` option supplies the transcript when it does not come from the payload, which is read again whenever it is absent.

The `onEvent` callback receives every AG-UI event as it arrives, `onFinish` the completed message, and `onError` anything the transport threw.

The `queue` option is read each time a message arrives while the thread is busy, so a ref you change applies to the next one. The transport options (`connection`, `headers`, `csrfToken`, and `credentials`) are read at the start of every request, so a ref you change reaches the next turn.

Each of these, except `onSessionChange`, is also a prop on `<Chat>`. On the component they are plain values rather than refs or getters, since Vue already tracks a prop.

## Status

You may use the `status` value to disable submit controls:

```vue
<template>
    <button :disabled="status !== 'ready'" @click="send(draft)">Send</button>
</template>
```

| Status      | Meaning                                                      |
| ----------- | ------------------------------------------------------------ |
| `ready`     | Nothing in flight                                            |
| `submitted` | Sent, waiting for the first event                            |
| `streaming` | Events arriving                                              |
| `resuming`  | Rejoined a run already in flight, replaying the events it already wrote |
| `error`     | The last request failed                                      |

A separate `streaming` boolean is also returned. The `can` object exposes what the thread supports: `can.approve`, `can.stream`, and `can.retry`. A handler bot neither pauses for approval nor replays a failed turn, so both are `false` for it.

## Messages

The `content` property is the answer with the streamed fragments already joined, which is all a simple transcript needs:

```vue
<template>
    <article v-for="message in messages" :key="message.id">
        <p>{{ message.content }}</p>
    </article>
</template>
```

The `parts` property is the same answer as an ordered list. You may render it instead when a turn uses tools, reasoning, or search, so each piece appears where it arrived rather than collected at the end:

```vue
<template>
    <article v-for="message in messages" :key="message.id">
        <template v-for="(part, index) in message.parts" :key="index">
            <div
                v-if="part.type === 'text'"
                v-html="renderStreamingMarkdown(part.text)"
            />

            <details v-else-if="part.type === 'reasoning'">
                <summary>Thinking</summary>
                <div v-html="renderStreamingMarkdown(part.text)" />
            </details>

            <div v-else-if="part.type === 'dynamic-tool'">
                {{ part.toolName }}: {{ part.state }}
                <p v-if="part.errorText">{{ part.errorText }}</p>
                <p v-else-if="part.output">{{ part.output }}</p>
            </div>

            <a v-else-if="part.type === 'source-url'" :href="part.url">
                {{ part.title ?? part.url }}
            </a>
        </template>
    </article>
</template>
```

A part is added when its content arrives, so a message that is still thinking has none at all. See [Waiting For A Turn](#waiting-for-a-turn). The `renderStreamingMarkdown` helper is covered under [Markdown](#markdown). The `reasoning` and `citations` properties remain on the message as flattened conveniences, but they do not express ordering.

Each message also carries its `status`, the `error` of a turn that failed, the `provider` and `model` that answered, its token `usage`, and `createdAt`. Besides the parts above, a part may be a `file` or a `data-*` extension part. A provider's own tools, such as web search, arrive as `data-provider-tool` parts, so you may show the search next to the answer it informed.

Messages sent from the browser are rendered immediately. The send itself answers with the run, not the message: the thread's stream hands the prompt back under its stored ID, naming the local copy as `clientMessageId`, so the local copy is kept rather than rendered twice and takes the stored ID once the run finishes.

## Sending

The `send` method takes the message, and resolves `false` when the chat did not keep it:

```ts
await send("What changed in this release?");
```

Per-page settings, such as a persona or a model, belong in the server route that renders `Converse::chat`, since a turn carries nothing but the message.

By default, messages sent during a run are queued and sent once the run finishes. The `queued` value holds the waiting messages, each with the `id` of the user message rendered for it and its `content`, so you may mark those messages as waiting. The queue lives in the browser, so messages still waiting when the page reloads are lost.

```ts
useChat(source, { queue: "drop" });
```

The `drop` mode ignores messages sent while busy, and `send` resolves `false` for them. The `interrupt` mode stops the current run on the server, waits for the stop to be accepted, then sends the new message. A provider call already in flight still finishes and is billed, and anything a tool already did stays done.

The same rule covers a message the server refuses because another tab's run holds the thread: the chat follows that run to its end, then sends the message, drops it, or stops that run first and sends it. The message is never lost silently, and a dropped one is handed back to the composer's draft.

You may cancel a run manually using the `cancel` method. The partial answer remains on screen:

```vue
<template>
    <button v-if="streaming" @click="cancel">Cancel</button>
</template>
```

## Approvals

A tool call may pause for a human. The message's `status` becomes `awaiting_approval`, and its `approvals` describe what that turn is waiting on:

```vue
<Chat :chat v-slot="{ messages, can, approve, reject, streaming }">
    <article v-for="message in messages" :key="message.id">
        <!-- the rest of the message -->

        <section v-if="can.approve && message.approvals.length">
            <div v-for="approval in message.approvals" :key="approval.id">
                <p>{{ approval.tool }}</p>
                <p v-if="approval.reason">{{ approval.reason }}</p>
                <pre>{{ approval.arguments }}</pre>

                <button :disabled="streaming" @click="approve(approval.id)">Approve</button>
                <button :disabled="streaming" @click="reject(approval.id)">Reject</button>
            </div>
        </section>
    </article>
</Chat>
```

You should render them on the message that asked rather than at the page level, so the request stays next to the tool call that raised it. The `can.approve` value reports whether the server allows it for this thread.

The top-level `pendingApprovals` holds the same approvals for the paused message, which is convenient for a banner or for disabling the composer:

```vue
<input :disabled="pendingApprovals.length > 0" />
```

The `approve` and `reject` methods each resume the run with a single decision. You may answer several at once using the `respond` method:

```ts
await respond({
    "call-1": { action: "approve" },
    "call-2": { action: "reject" },
});
```

A resume sends decisions, not another user message. A decision approves or rejects the call as the model made it: it carries no changed arguments and no reason. The server may refuse decisions that no longer match the paused tool calls, answering with the approvals still waiting, which the chat puts back on the message.

## Errors

A failed request leaves the message on screen and populates three values:

```vue
<script setup lang="ts">
const { error, errorCode, validationErrors, retry, clearError } = useChat(
    () => props.chat,
);
</script>
```

The `error` value is the message, while `errorCode` names the reason when the server gave one, such as `approval_mismatch` for a resume that no longer matches the pause.

The `validationErrors` value is keyed by field, taken straight from a 422 response.

The `retry` method replays the failed request, keeping the prompt, while `clearError` dismisses the error without resending.

## Inertia

The package does not depend on Inertia, so the same composable works in a Vue application rendered from Blade. The transcript is read from the latest payload or `history` option, so partial reloads and prepended pages update the existing chat.

For a paged transcript, `infiniteScrollProps` is ready to spread onto Inertia 3's `<InfiniteScroll>`:

```vue
<Chat :chat v-slot="{ messages, infiniteScrollProps }">
    <InfiniteScroll v-if="infiniteScrollProps" v-bind="infiniteScrollProps">
        <article v-for="message in messages" :key="message.id">
            <!-- the message -->
        </article>
    </InfiniteScroll>

    <template v-else>
        <article v-for="message in messages" :key="message.id">
            <!-- the message -->
        </article>
    </template>
</Chat>
```

It carries `data`, `reverse`, `preserveUrl`, and a `buffer` that starts fetching before the reader reaches the top. On an Inertia 3 page, `Converse::chat` sends the newest page of the transcript (50 messages unless you call `perPage`) as a scroll prop and names its path, so `<InfiniteScroll>` loads older pages as the reader scrolls up and the chat renders them above the newest. It is `null` when the payload does not name where the transcript lives, as in an application without Inertia, which receives the newest page as a plain array that the `v-else` branch renders.

Nest only the messages in `<InfiniteScroll>`, and pass `reset: ['chat.messages']` to the visit that starts a new conversation (Inertia's `<Form>` takes it through `options`, `<Link>` cannot): `<InfiniteScroll>` keeps its cursors across visits to the same page, so a new conversation must not load the previous thread's older pages.

## The Composer

The `useChatComposer` composable holds the input draft and submits it through the chat store:

```vue
<script setup lang="ts">
import { useChat, useChatComposer } from "@laravel/converse-vue";

const chat = useChat(() => props.chat);
const { draft, submit } = useChatComposer(chat.store);
</script>

<template>
    <form @submit.prevent="submit()">
        <input v-model="draft" />
    </form>
</template>
```

Submitting clears the draft automatically. The composable also returns the `clear` method, which empties the draft without sending it.

## Anchoring The Transcript

The `useTranscriptScroll` composable anchors the newest prompt near the top of the transcript while the answer grows:

```vue
<script setup lang="ts">
import { useTranscriptScroll } from "@laravel/converse-vue";

const { container, spacerStyle, beginTurn } = useTranscriptScroll();
</script>

<template>
    <div ref="container" class="overflow-y-auto">
        <!-- messages -->
        <div :style="spacerStyle" />
    </div>
</template>
```

Bind `container` to the scrollable element and render `spacerStyle` on an empty element placed last inside it, then call `beginTurn` right after sending. The anchor is released once the user scrolls. The `<Chat>` component does this for you unless you pass `:anchor-prompts="false"`.

You may pass an `offset` to change the distance from the top of the container:

```ts
useTranscriptScroll({ offset: 48 });
```

## Waiting For A Turn

A turn is added the moment it is sent, and a part is only added once its content arrives, so there is a stretch where the answer exists with nothing in it. The `isAwaitingContent` helper is true for exactly that stretch:

```vue
<Chat :chat v-slot="{ messages, isAwaitingContent }">
    <div v-for="message in messages" :key="message.id">
        <p v-if="isAwaitingContent(message)">Thinking…</p>
    </div>
</Chat>
```

It becomes false at the first token, tool call, or citation, and is false for a turn that failed or paused before saying anything. You may import it from the package to use it outside the slot.

## Markdown

Markdown often arrives before links or code fences are complete. The `renderStreamingMarkdown` helper escapes the input and renders a small subset for partial strings:

```vue
<script setup lang="ts">
import { renderStreamingMarkdown } from "@laravel/converse-vue";
</script>

<template>
    <div v-html="renderStreamingMarkdown(message.content)" />
</template>
```

It is a convenience, not a requirement. You may use it, `marked`, or nothing at all. The server never sends HTML.

## Syncing Other Tabs

A chat stops reading the thread once nothing on it is live, so an idle page holds no connection open, and a turn sent from another tab or device appears on the next send or reload. The `sync` function catches up on the thread from the offset already read, and follows any run that is live until it finishes. Calling it while a read is in flight reuses that read, so you may call it on an interval, when the window regains focus, or from a broadcast:

```ts
const { sync } = useChat(() => props.chat);

setInterval(() => sync(), 5000);

Echo.private(`chat.${userId}`).listen("MessageSent", () => sync());
```

## The Transport

By default, each message is sent as a JSON `POST` request to `payload.endpoint`, which claims a run for the thread and answers with the run's ID and the thread `offset` its events begin after. Every event on the thread, whichever tab or device sent the turn, is read with a `GET` request to `payload.streamEndpoint` as server-sent events, each carrying its position in the thread as its `id`. The chat keeps that read open while a run on the thread is live, so a turn another tab started keeps arriving after a reload, and its own prompt, which comes back on the same stream, is recognised rather than shown twice. Once nothing is live, the read ends. A dropped connection reconnects from the last event it applied. The CSRF token is discovered for you, from a `csrf-token` meta tag or Laravel's `XSRF-TOKEN` cookie.

When the web connection uses the `poll` transport, the server never holds the read open. Each read returns once it has caught up, and the chat reads again after the interval the server sends, for as long as a run is live.

The payload's `streamEndpoint` is the `converse.{connection}.stream` route with `:thread` standing in for the thread ID, so the page never writes the URL out itself.

The payload's `offset` is the thread position its transcript was rendered at. A chat that reads one follows the thread from there on mount, so a reloaded page picks up an answer that was still arriving without replaying the ones it already shows. The `status` value is `resuming` while that catch-up is in flight, the `session` value holds the thread ID and the offset read so far, and `onSessionChange` reports each move of it. A message sent while a turn from another tab is answering waits for it, as `queue` says, and `cancel` stops whichever run is answering.

You may send the request yourself by passing a `connection`:

```ts
useChat(source, {
    connection: async ({ body, signal, onEvent }) => {
        // Call `onEvent` with each AG-UI event as it arrives.
    },
});
```

A connection replaces the transport, not the URL, since the endpoint already comes from the payload. This is how a turn may be driven over a WebSocket, or with no server at all. A chat given its own `connection` does not read the `headers`, `csrfToken`, or `credentials` options, so pass those to the connection instead.

## License

Laravel Converse is open-sourced software licensed under the [MIT license](LICENSE.md).
