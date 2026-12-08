import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

export default defineConfig({
	plugins: [react()],
	base: './',
	build: {
		outDir: 'build',
		emptyOutDir: true,
		manifest: true,
		target: 'es2022',
		rolldownOptions: {
			input: 'frontend/main.tsx',
		},
	},
});
