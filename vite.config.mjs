import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import autoprefixer from 'autoprefixer';
import { defineConfig } from 'vite';

/**
 * Writes `manifest.json` next to the built assets.
 *
 * The format matches what `JsonManifestVersionStrategy` (symfony/asset) reads
 * and what `bin/console template:generate-sri` expects:
 *
 *   { "/css/help.css": "/css/help.css?id=<content hash>" }
 */
function versionManifest() {
    return {
        name: 'help-version-manifest',
        apply: 'build',
        // Runs after the files are written, so the hash covers the final (minified) output
        writeBundle(options, bundle) {
            const manifest = {};

            for (const fileName of Object.keys(bundle).sort()) {
                if (!fileName.endsWith('.css')) {
                    continue;
                }

                const hash = createHash('md5')
                    .update(readFileSync(join(options.dir, fileName)))
                    .digest('hex');

                manifest[`/${fileName}`] = `/${fileName}?id=${hash}`;
            }

            writeFileSync(join(options.dir, 'manifest.json'), JSON.stringify(manifest, null, 4) + '\n');
        },
    };
}

export default defineConfig(({ mode }) => ({
    // Public URL of www/media; image URLs in the CSS are rewritten to `/media/images/...` (same as Mix did)
    base: '/media/',
    publicDir: false,
    css: {
        postcss: {
            plugins: [autoprefixer()],
        },
        preprocessorOptions: {
            scss: {
                // Don't report deprecations from Bootstrap's own Sass code
                quietDeps: true,
            },
        },
    },
    build: {
        outDir: 'www/media',
        // www/media also holds committed images and scripts, so never wipe it
        emptyOutDir: false,
        minify: mode === 'production',
        cssMinify: mode === 'production',
        // Never inline images as data: URIs, the production CSP doesn't allow them
        assetsInlineLimit: 0,
        rollupOptions: {
            input: {
                help: 'assets/scss/help.scss',
            },
            output: {
                // Stable file names; cache busting is done via the `?id=` hash from manifest.json
                assetFileNames: (asset) => (asset.names[0] ?? '').endsWith('.css')
                    ? 'css/[name][extname]'
                    : 'images/[name][extname]',
            },
        },
    },
    plugins: [versionManifest()],
}));
