// @ts-check
import { defineConfig } from 'astro/config';

// https://astro.build/config
export default defineConfig({// 本番ビルド時は '/task-chat'、ローカル開発時は '/' にする
  base: process.env.NODE_ENV === 'production' ? '/mrc' : '/',
});
