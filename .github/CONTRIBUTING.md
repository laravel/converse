# Contribution Guide

The Laravel contributing guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Local Development

You may install Converse from a local checkout by adding it as a Composer path repository and linking both JavaScript packages, since the framework package depends on the core package:

```shell
composer config repositories.converse path ../converse
composer require laravel/converse:@dev
pnpm add @laravel/converse-react@link:../converse/packages/react @laravel/converse@link:../converse/packages/converse
```

A linked package resolves its own copy of the framework, so dedupe it in your `vite.config.ts` with `resolve: { dedupe: ['react', 'react-dom'] }` (or `['vue']` for Vue). For React, also point TypeScript at your application's types in the `paths` of your `tsconfig.json`: `"react": ["./node_modules/@types/react"]` and `"react/*": ["./node_modules/@types/react/*"]`.
