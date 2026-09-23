import { resolve } from 'path'
import { defineConfig } from 'vite'
import dts from 'vite-plugin-dts'

export default defineConfig({
  plugins: [
    dts({
      insertTypesEntry: true,
      rollupTypes: true,
      include: ['src/**/*.ts'],
    }),
  ],
  build: {
    lib: {
      entry: resolve(__dirname, 'src/index.ts'),
      name: 'LaravelConverseReact',
      fileName: (format) => `index.${format}.js`,
    },
    rollupOptions: {
      external: ['react', '@laravel/converse'],
      output: {
        globals: {
          react: 'React',
          '@laravel/converse': 'LaravelConverse',
        },
      },
    },
  },
})
