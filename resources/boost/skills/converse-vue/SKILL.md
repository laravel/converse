---
name: converse-vue
description: Laravel Converse web chat page in Vue with `@laravel/converse-vue`. Use when a Vue page renders a `Converse::chat()` payload or imports from `@laravel/converse-vue`. For server-side bots, routes, or the `web` connection, use converse-development.
license: MIT
metadata:
  author: laravel
---

# Converse for Vue

The page renders a chat whose bot, routes, and turns live on the server. `Converse::chat()` gives the page a payload with the thread's newest messages and the bot's URLs. `@laravel/converse-vue` sends messages, follows each answer as it streams, and exposes the transcript to the template.

## Find the full API

This skill ships with the installed Converse release. Every prop, slot value, and composable it names exists in that release. For full options and types, read these sources:

- The Converse web chat documentation. Run `search-docs` with these headings as queries: "Rendering the Chat", "Scrolling the Transcript", "Paginating Messages", "Starting New Threads", "Sending Messages From the Browser", "Sending Files From the Browser", "Approving Tools in the Browser", "Handling Errors", "Limiting Turns", and "Building Your Own Chat". If `search-docs` returns nothing about Converse, read the "Web Chat" section of `vendor/laravel/converse/README.md`. Every example there shows both Vue and React.
- `node_modules/@laravel/converse-vue/README.md`, for the lower-level API: "The `useChat` Composable", "Status", "Messages", "The Composer", "Anchoring The Transcript", "The Transport", and "`<Chat>` Props".
- `node_modules/@laravel/converse-vue/dist/index.d.ts`, for exact exports and types such as `ChatPayload`, `ChatMessage`, and each message part.

Server work belongs to the `converse-development` skill. That work includes the page route, the `web` connection, guests, and queued turns.

## Pick the component or composable

- Render a chat page → the renderless `<Chat :chat>` component, with everything rendered from its default slot
- Read chat state outside the template → `useChat(() => props.chat, options)`, with `useChatComposer` and `useTranscriptScroll` wired by hand
- Load older messages as the user scrolls up → Inertia's `<InfiniteScroll v-bind="infiniteScrollProps">` around the messages
- Start a new conversation → Inertia's `<Form>`, which posts to the server's new-thread route and resets `chat.messages`
- Show turns sent from another tab or device → `sync()` through a template ref on `<Chat>`, such as from an Echo listener

## Render a minimal page

A minimal page renders each message and a form that sends the draft:

```vue
<script setup lang="ts">
import { Chat, renderStreamingMarkdown } from "@laravel/converse-vue";
import type { ChatPayload } from "@laravel/converse-vue";

defineProps<{ chat: ChatPayload }>();
</script>

<template>
    <Chat :chat v-slot="{ messages, composer, isAwaitingContent }">
        <div v-for="message in messages" :key="message.key">
            <p v-if="isAwaitingContent(message)">Thinking...</p>
            <div v-else v-html="renderStreamingMarkdown(message.content)" />
        </div>

        <form @submit.prevent="composer.submit()">
            <input v-model="composer.draft" />
            <button type="submit">Send</button>
        </form>
    </Chat>
</template>
```

`php artisan converse:install` scaffolds a complete page. Read that page before you build one from scratch.

## Render each message and control

- Converse sends Markdown, and a streaming answer may hold unclosed syntax. Render the answer with `renderStreamingMarkdown()`, which escapes its input.
- For turns with tools or reasoning, render `message.parts` in order. `message.content` holds only the text.
- Show the retry button only while `can.retry` is true, and approvals only while `can.approve` is true. Handler bots grant neither.
- Messages queued during a turn live only in the browser, so a reload discards them.
- A message over the server's limits sets the `errorCode` `rate_limited` or `concurrent_turn_limit`, and `error` holds the text to show the user. After `rate_limited`, the chat queues that message and any new ones until `waitingUntil` has passed, then sends them, so keep the input enabled.

## Wire the page

- Pass `useChat` a getter, `() => props.chat`, so Inertia partial reloads and older pages update the transcript.
- Prompt anchoring needs three things: `:ref="composer.container"` on the scrollable element, `promptAttribute` on each user message, and an empty last child with `:style="composer.spacerStyle"`. Make the transcript scroll instead of the page.
- Place only the messages inside `<InfiniteScroll>`. Without Inertia, `infiniteScrollProps` is `null`.
- Attach files with `composer.addFiles()`. Put `:accept="composer.accept"` on the file input, clear its `value` after each pick so the same file may be picked again, and show `composer.rejectedFiles`, which lists each file the upload limits rejected with its `reason`. A paste that carries files should call `preventDefault()`, or a copied file's name lands in the draft as text.
- Start a new conversation with Inertia's `<Form>` and `reset: ['chat.messages']`. A `<Link>` cannot reset the paged transcript, so the new thread would show the previous thread's older messages.
- The component is SSR safe. Keep `window` access and thread reads in `onMounted` or later.
- To link a local Converse checkout, link both `@laravel/converse-vue` and `@laravel/converse`. Then add `resolve: { dedupe: ['vue'] }` to `vite.config.ts`.

## Verify the page

1. Build the page and send a message.
2. Reload while an answer is still arriving. Confirm that the answer resumes.
3. Try every control the bot supports: approve, reject, cancel, retry, a message sent while busy, a message with a file, and a new conversation.
4. Run the application's frontend type check, its linters, and its PHP tests for the page route.

The page is verified when every control changes the transcript as expected and the type check passes.
