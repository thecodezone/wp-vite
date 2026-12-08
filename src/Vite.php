<?php

namespace CodeZone\WpVite;

/**
 * Registers and enqueues Vite entry points as WordPress scripts and styles.
 *
 * In production it reads the build manifest and registers the entry's
 * hashed script and every stylesheet it needs. While the Vite dev server is
 * running (it writes vite-dev-server.json into the build directory), it loads
 * the entry and the Vite client straight from the dev server instead, so hot
 * module replacement works.
 */
class Vite
{
    /**
     * The handle of the Vite client script in dev mode.
     */
    const CLIENT_HANDLE = 'vite-client';

    /**
     * Script handles to print as ES modules.
     *
     * @var array<string, true>
     */
    protected static array $module_handles = [];

    /**
     * Register an entry point's script and styles without enqueueing them.
     *
     * Options:
     * - handle (string): the script handle; styles use it too, numbered after the first. Defaults to one made from the entry.
     * - dependencies (string[]): script dependencies.
     * - css-dependencies (string[]): style dependencies.
     * - css-media (string): the stylesheets' media attribute. Default "all".
     * - css-only (bool): in production, register only the stylesheets. Default false.
     * - in-footer (bool): print the script in the footer. Default false.
     * - strategy (string): "defer" or "async".
     * - url (string): the build directory's URL, when it can't be worked out from its path.
     *
     * Underscored option names (in_footer, css_only, ...) work too.
     *
     * @param string $dir The build directory (Vite's outDir).
     * @param string $entry The entry's source path, as in the Vite config's input.
     * @param array $options See above.
     *
     * @return array{scripts: string[], styles: string[]}|null The registered handles, or null when the entry couldn't be loaded.
     */
    public static function register( string $dir, string $entry, array $options = [] ): ?array
    {
        $options = static::normalize_options( $entry, $options );

        try {
            $manifest = Manifest::for_dir( $dir );

            return $manifest->is_dev()
                ? static::register_dev( $manifest, $entry, $options )
                : static::register_build( $manifest, $entry, $options );
        } catch ( ViteException $e ) {
            static::warn( $e->getMessage() );
            return null;
        }
    }

    /**
     * Register and enqueue an entry point's script and styles.
     *
     * @param string $dir The build directory (Vite's outDir).
     * @param string $entry The entry's source path, as in the Vite config's input.
     * @param array $options See register().
     *
     * @return array{scripts: string[], styles: string[]}|null The enqueued handles, or null when the entry couldn't be loaded.
     */
    public static function enqueue( string $dir, string $entry, array $options = [] ): ?array
    {
        $handles = static::register( $dir, $entry, $options );
        if ( $handles === null ) {
            return null;
        }

        foreach ( $handles['scripts'] as $handle ) {
            wp_enqueue_script( $handle );
        }
        foreach ( $handles['styles'] as $handle ) {
            wp_enqueue_style( $handle );
        }

        return $handles;
    }

    /**
     * Register an entry from the production build.
     *
     * @param Manifest $manifest The build manifest.
     * @param string $entry The entry.
     * @param array $options Normalized options.
     *
     * @return array{scripts: string[], styles: string[]}
     * @throws ViteException When the entry isn't in the manifest or the URL can't be worked out.
     */
    protected static function register_build( Manifest $manifest, string $entry, array $options ): array
    {
        $files = $manifest->entry_files( $entry );
        $base_url = $options['url'] !== '' ? rtrim( $options['url'], '/' ) : static::dir_url( $manifest->dir() );
        $handle = $options['handle'];
        $handles = [ 'scripts' => [], 'styles' => [] ];

        foreach ( $files['css'] as $i => $file ) {
            $style_handle = $i === 0 ? $handle : $handle . '-' . $i;
            wp_register_style( $style_handle, $base_url . '/' . $file, $options['css-dependencies'], null, $options['css-media'] );
            $handles['styles'][] = $style_handle;
        }

        if ( ! $options['css-only'] ) {
            wp_register_script( $handle, $base_url . '/' . $files['js'], $options['dependencies'], null, static::script_args( $options ) );
            static::as_module( $handle );
            $handles['scripts'][] = $handle;
        }

        return $handles;
    }

    /**
     * Register an entry from the running dev server, after the Vite client.
     *
     * @param Manifest $manifest The dev server manifest.
     * @param string $entry The entry.
     * @param array $options Normalized options.
     *
     * @return array{scripts: string[], styles: string[]}
     */
    protected static function register_dev( Manifest $manifest, string $entry, array $options ): array
    {
        $server = $manifest->dev_server_url();

        if ( ! wp_script_is( self::CLIENT_HANDLE, 'registered' ) ) {
            wp_register_script( self::CLIENT_HANDLE, $server . '@vite/client', [], null, [ 'in_footer' => false ] );
            static::as_module( self::CLIENT_HANDLE );
        }

        $handle = $options['handle'];
        $dependencies = array_values( array_unique( array_merge( [ self::CLIENT_HANDLE ], $options['dependencies'] ) ) );

        wp_register_script( $handle, $server . ltrim( $entry, '/' ), $dependencies, null, static::script_args( $options ) );
        static::as_module( $handle );

        // In dev, Vite injects the entry's CSS from its JavaScript, so there are no stylesheets to register.
        return [ 'scripts' => [ $handle ], 'styles' => [] ];
    }

    /**
     * Print a script handle as an ES module.
     *
     * @param string $handle The script handle.
     *
     * @return void
     */
    protected static function as_module( string $handle ): void
    {
        if ( ! static::$module_handles ) {
            add_filter( 'script_loader_tag', [ static::class, 'module_tag' ], 10, 3 );
        }

        static::$module_handles[ $handle ] = true;
    }

    /**
     * Add type="module" to the script tag of a module handle.
     *
     * Only the tag with a src is changed, so inline scripts printed with it
     * (such as wp_localize_script() data) stay classic scripts.
     *
     * @param string $tag The script HTML.
     * @param string $handle The script handle.
     *
     * @return string
     */
    public static function module_tag( $tag, $handle ): string
    {
        if ( ! isset( static::$module_handles[ $handle ] ) ) {
            return (string) $tag;
        }

        return (string) preg_replace_callback(
            '/<script\b([^>]*)>/i',
            function ( $match ) {
                if ( stripos( $match[1], ' src=' ) === false ) {
                    return $match[0];
                }
                $attributes = preg_replace( '/\s+type=(["\'])[^"\']*\1/i', '', $match[1] );
                return '<script type="module"' . $attributes . '>';
            },
            (string) $tag
        );
    }

    /**
     * The URL of a build directory inside the WordPress install.
     *
     * @param string $dir The build directory.
     *
     * @return string
     * @throws ViteException When the directory isn't under the plugins, content or WordPress directory.
     */
    protected static function dir_url( string $dir ): string
    {
        $dir = static::normalize_path( $dir );

        $roots = [];
        if ( defined( 'WP_PLUGIN_DIR' ) && function_exists( 'plugins_url' ) ) {
            $roots[] = [ WP_PLUGIN_DIR, 'plugins_url' ];
        }
        if ( defined( 'WP_CONTENT_DIR' ) && function_exists( 'content_url' ) ) {
            $roots[] = [ WP_CONTENT_DIR, 'content_url' ];
        }
        if ( defined( 'ABSPATH' ) && function_exists( 'site_url' ) ) {
            $roots[] = [ ABSPATH, 'site_url' ];
        }

        foreach ( $roots as list( $root, $to_url ) ) {
            $root = rtrim( static::normalize_path( $root ), '/' );
            if ( $dir === $root || strpos( $dir, $root . '/' ) === 0 ) {
                return rtrim( call_user_func( $to_url, ltrim( substr( $dir, strlen( $root ) ), '/' ) ), '/' );
            }
        }

        throw new ViteException( sprintf( 'Can\'t work out the URL of %s. Pass it as the "url" option.', $dir ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output; a developer-facing message.
    }

    /**
     * Use forward slashes, so Windows paths compare cleanly.
     *
     * @param string $path The path.
     *
     * @return string
     */
    protected static function normalize_path( string $path ): string
    {
        return function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
    }

    /**
     * The $args for wp_register_script().
     *
     * @param array $options Normalized options.
     *
     * @return array
     */
    protected static function script_args( array $options ): array
    {
        $args = [ 'in_footer' => $options['in-footer'] ];
        if ( $options['strategy'] !== '' ) {
            $args['strategy'] = $options['strategy'];
        }

        return $args;
    }

    /**
     * Fill in defaults, and accept underscored option names.
     *
     * @param string $entry The entry.
     * @param array $options The options given.
     *
     * @return array
     */
    protected static function normalize_options( string $entry, array $options ): array
    {
        foreach ( $options as $key => $value ) {
            $dashed = str_replace( '_', '-', (string) $key );
            if ( ! array_key_exists( $dashed, $options ) ) {
                $options[ $dashed ] = $value;
            }
        }

        $default_handle = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $entry ) ), '-' );

        return [
            'handle'           => (string) ( $options['handle'] ?? $default_handle ),
            'dependencies'     => (array) ( $options['dependencies'] ?? [] ),
            'css-dependencies' => (array) ( $options['css-dependencies'] ?? [] ),
            'css-media'        => (string) ( $options['css-media'] ?? 'all' ),
            'css-only'         => (bool) ( $options['css-only'] ?? false ),
            'in-footer'        => (bool) ( $options['in-footer'] ?? false ),
            'strategy'         => (string) ( $options['strategy'] ?? '' ),
            'url'              => (string) ( $options['url'] ?? '' ),
        ];
    }

    /**
     * Report a problem without breaking the page, when debugging.
     *
     * @param string $message The message.
     *
     * @return void
     */
    protected static function warn( string $message ): void
    {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            trigger_error( esc_html( 'WP Vite: ' . $message ), E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
        }
    }
}
