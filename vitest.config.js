import { defineConfig } from 'vitest/config';

export default defineConfig({
    test: {
        // Session.js работает с document.cookie, localStorage/sessionStorage
        environment: 'jsdom',
        globals: true,
        include: ['tests/client/**/*.test.js'],
        setupFiles: ['./tests/client/setup.js'],
    },
});
