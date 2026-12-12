import { fileURLToPath } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { configDefaults, defineConfig } from 'vitest/config';

// Standalone Vitest config for the repository's own Node scripts (the guards in `scripts/`) and the
// Control Panel page tests (`tests/js/`). The add-on's PHP tests run under Pest, not here.
//
// The pages import Statamic's own components, which live in `vendor/` and need the Control Panel
// to run. The tests alias them to the light stand-ins in `tests/js/stubs/`.
export default defineConfig({
    plugins: [vue()],
    resolve: {
        alias: {
            '@statamic/cms/ui': fileURLToPath(new URL('./tests/js/stubs/ui.js', import.meta.url)),
            '@statamic/cms/inertia': fileURLToPath(new URL('./tests/js/stubs/inertia.js', import.meta.url)),
        },
    },
    test: {
        // `.claude/worktrees/` holds full checkouts of other branches, each carrying its own copy
        // of every test file; without the exclude the primary collects them all.
        include: ['scripts/**/*.test.mjs', 'tests/js/**/*.test.js'],
        exclude: [...configDefaults.exclude, '.claude/worktrees/**'],
        environment: 'node',
        // A forked worker was measured timing out before it started on Windows while jsdom loaded (10 of 13 s);
        // threads start sooner.
        pool: 'threads',
    },
});
