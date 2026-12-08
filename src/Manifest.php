<?php

namespace CodeZone\WpVite;

/**
 * The Vite output for one build directory: either the production build
 * manifest, or the dev server's details while `vite` is running.
 */
class Manifest
{
    /**
     * The file the Vite dev server plugin writes while it runs.
     */
    const DEV_SERVER_FILE = 'vite-dev-server.json';

    /**
     * Where Vite writes the build manifest: Vite 5+ first, then Vite 4 and earlier.
     */
    const MANIFEST_FILES = [ '.vite/manifest.json', 'manifest.json' ];

    /**
     * Loaded manifests, by directory.
     *
     * @var array<string, Manifest>
     */
    protected static array $loaded = [];

    protected string $dir;

    /**
     * Build manifest chunks, keyed by source path.
     *
     * @var array<string, array>
     */
    protected array $chunks = [];

    /**
     * Dev server details, or null for a production build.
     *
     * @var array|null
     */
    protected ?array $dev_server = null;

    /**
     * @param string $dir The build directory.
     * @param array $chunks The build manifest.
     * @param array|null $dev_server The dev server details, if it is running.
     */
    public function __construct( string $dir, array $chunks = [], ?array $dev_server = null )
    {
        $this->dir = rtrim( $dir, '/\\' );
        $this->chunks = $chunks;
        $this->dev_server = $dev_server;
    }

    /**
     * Load the manifest for a build directory, once per request.
     *
     * @param string $dir The build directory.
     *
     * @return Manifest
     * @throws ViteException When neither a dev server file nor a build manifest can be read.
     */
    public static function for_dir( string $dir ): Manifest
    {
        $dir = rtrim( $dir, '/\\' );

        if ( ! isset( static::$loaded[ $dir ] ) ) {
            static::$loaded[ $dir ] = static::load( $dir );
        }

        return static::$loaded[ $dir ];
    }

    /**
     * Forget loaded manifests (for tests, or after a rebuild in a long process).
     *
     * @return void
     */
    public static function flush(): void
    {
        static::$loaded = [];
    }

    /**
     * Read the dev server file or the build manifest from disk.
     *
     * @param string $dir The build directory.
     *
     * @return Manifest
     * @throws ViteException When neither can be read.
     */
    protected static function load( string $dir ): Manifest
    {
        $dev_file = $dir . '/' . self::DEV_SERVER_FILE;
        if ( is_readable( $dev_file ) ) {
            return new static( $dir, [], static::read_json( $dev_file ) );
        }

        foreach ( self::MANIFEST_FILES as $name ) {
            $file = $dir . '/' . $name;
            if ( is_readable( $file ) ) {
                return new static( $dir, static::read_json( $file ) );
            }
        }

        throw new ViteException( sprintf( 'No Vite manifest found in %s. Run the Vite build first.', $dir ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output; a developer-facing message.
    }

    /**
     * Decode a JSON file into an array.
     *
     * @param string $file The file.
     *
     * @return array
     * @throws ViteException When it isn't a JSON object.
     */
    protected static function read_json( string $file ): array
    {
        $data = json_decode( (string) file_get_contents( $file ), true );

        if ( ! is_array( $data ) ) {
            throw new ViteException( sprintf( '%s is not valid JSON.', $file ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output; a developer-facing message.
        }

        return $data;
    }

    /**
     * The build directory.
     *
     * @return string
     */
    public function dir(): string
    {
        return $this->dir;
    }

    /**
     * Whether the Vite dev server is running.
     *
     * @return bool
     */
    public function is_dev(): bool
    {
        return $this->dev_server !== null;
    }

    /**
     * The dev server URL that source paths resolve against, ending in a slash.
     *
     * @return string
     */
    public function dev_server_url(): string
    {
        $origin = (string) ( $this->dev_server['origin'] ?? '' );
        if ( $origin === '' ) {
            $port = (int) ( $this->dev_server['port'] ?? 5173 );
            $origin = 'http://localhost:' . $port;
        }

        $base = (string) ( $this->dev_server['base'] ?? '/' );

        return rtrim( $origin, '/' ) . '/' . ltrim( rtrim( $base, '/' ) . '/', '/' );
    }

    /**
     * The production files for an entry point: its script, and every
     * stylesheet it needs, including those of the chunks it imports.
     *
     * @param string $entry The entry's source path, as in the Vite config's input.
     *
     * @return array{js: string, css: string[], imports: string[]} Paths relative to the build directory.
     * @throws ViteException When the entry isn't in the manifest.
     */
    public function entry_files( string $entry ): array
    {
        if ( ! isset( $this->chunks[ $entry ]['file'] ) ) {
            throw new ViteException( sprintf( '"%s" is not an entry in the Vite manifest in %s.', $entry, $this->dir ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output; a developer-facing message.
        }

        $css = [];
        $imports = [];
        $seen = [];
        $this->collect( $entry, $css, $imports, $seen );

        return [
            'js'      => $this->chunks[ $entry ]['file'],
            'css'     => array_values( array_unique( $css ) ),
            'imports' => array_values( array_unique( $imports ) ),
        ];
    }

    /**
     * Walk a chunk's static imports, gathering stylesheets and imported files.
     *
     * Dynamic imports are left alone: they load, with their own CSS, when the code asks for them.
     *
     * @param string $key The chunk's manifest key.
     * @param array $css Stylesheets found so far.
     * @param array $imports Imported scripts found so far.
     * @param array $seen Chunks already walked, to stop on cycles.
     *
     * @return void
     */
    protected function collect( string $key, array &$css, array &$imports, array &$seen ): void
    {
        if ( isset( $seen[ $key ] ) || ! isset( $this->chunks[ $key ] ) ) {
            return;
        }
        $seen[ $key ] = true;

        $chunk = $this->chunks[ $key ];

        foreach ( $chunk['imports'] ?? [] as $import ) {
            if ( isset( $seen[ $import ] ) ) {
                continue;
            }
            if ( isset( $this->chunks[ $import ]['file'] ) ) {
                $imports[] = $this->chunks[ $import ]['file'];
            }
            $this->collect( $import, $css, $imports, $seen );
        }

        foreach ( $chunk['css'] ?? [] as $file ) {
            $css[] = $file;
        }
    }
}
