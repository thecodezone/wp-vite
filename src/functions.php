<?php

namespace CodeZone\WpVite;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Register a Vite entry point's script and styles. See Vite::register().
 *
 * @param string $dir The build directory (Vite's outDir).
 * @param string $entry The entry's source path, as in the Vite config's input.
 * @param array $options Options; see Vite::register().
 *
 * @return array{scripts: string[], styles: string[]}|null The registered handles, or null on failure.
 */
function register_asset( string $dir, string $entry, array $options = [] ): ?array
{
    return Vite::register( $dir, $entry, $options );
}

/**
 * Register and enqueue a Vite entry point's script and styles. See Vite::register().
 *
 * @param string $dir The build directory (Vite's outDir).
 * @param string $entry The entry's source path, as in the Vite config's input.
 * @param array $options Options; see Vite::register().
 *
 * @return array{scripts: string[], styles: string[]}|null The enqueued handles, or null on failure.
 */
function enqueue_asset( string $dir, string $entry, array $options = [] ): ?array
{
    return Vite::enqueue( $dir, $entry, $options );
}
