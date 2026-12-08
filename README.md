# WP Vite

Load [Vite](https://vite.dev)-built scripts and styles in WordPress plugins and themes.

- **Production:** reads Vite's build manifest (`.vite/manifest.json` or `manifest.json` in the build directory) and registers the entry's hashed script as an ES module, plus every stylesheet it needs, including the CSS of the chunks it imports.
- **Development:** while the Vite dev server is running it writes `vite-dev-server.json` into the build directory, and WP Vite loads the entry and the Vite client straight from the dev server, so hot module replacement works. The [`@kucrut/vite-for-wp`](https://www.npmjs.com/package/@kucrut/vite-for-wp) Vite plugin (MIT) writes that file; any plugin that writes `{ "origin": "...", "base": "/", "port": 5173 }` works.

Licensed GPL-2.0-or-later, so it can ship in GPLv2 and GPLv3 plugins alike.

## Install

```bash
composer require codezone/wp-vite
```

Requires PHP 7.4+. The `strategy` option needs WordPress 6.3+.

## Use

```php
use function CodeZone\WpVite\enqueue_asset;

add_action( 'wp_enqueue_scripts', function () {
    enqueue_asset(
        plugin_dir_path( __FILE__ ) . 'dist',  // Vite's outDir
        'resources/js/plugin.js',              // the entry, as in the Vite config's input
        [
            'handle'    => 'my-plugin',
            'in-footer' => true,
            'strategy'  => 'defer',
        ]
    );

    // The handle is a normal script handle.
    wp_localize_script( 'my-plugin', 'MyPlugin', [ 'nonce' => wp_create_nonce( 'wp_rest' ) ] );
} );
```

`register_asset()` takes the same arguments and only registers. Both return the handles they registered, `[ 'scripts' => [...], 'styles' => [...] ]`, or `null` if the manifest or entry couldn't be found (with a warning when `WP_DEBUG` is on).

### Options

| Option | Default | |
| --- | --- | --- |
| `handle` | made from the entry | Script handle. Stylesheets use it too, numbered after the first (`my-plugin`, `my-plugin-1`, ...). |
| `dependencies` | `[]` | Script dependencies. |
| `css-dependencies` | `[]` | Stylesheet dependencies. |
| `css-media` | `all` | The stylesheets' `media`. |
| `css-only` | `false` | In production, register only the stylesheets. |
| `in-footer` | `false` | Print the script in the footer. |
| `strategy` | none | `defer` or `async`. |
| `url` | worked out from the path | The build directory's URL, for a directory outside the plugins, content or WordPress directory. |

Underscored names (`in_footer`, `css_only`, ...) work too.

The script tag gets `type="module"`; inline scripts printed with it, such as `wp_localize_script()` data, stay classic scripts. Dynamic imports aren't preloaded: they load, with their own CSS, when the code asks for them.

## Tests

```bash
composer install
composer test
```
