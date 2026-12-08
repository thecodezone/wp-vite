<?php

namespace CodeZone\WpVite\Tests;

use CodeZone\WpVite\Manifest;
use CodeZone\WpVite\ViteException;
use CodeZone\WpVite\Vite;
use PHPUnit\Framework\TestCase;
use function CodeZone\WpVite\enqueue_asset;

class ViteTest extends TestCase
{
    protected string $dir;

    protected function setUp(): void
    {
        wp_stub_reset();
        Manifest::flush();
        $this->dir = sys_get_temp_dir() . '/wp-vite-test-' . uniqid();
        mkdir( $this->dir, 0777, true );
    }

    protected function tearDown(): void
    {
        foreach ( [ 'vite-dev-server.json', 'manifest.json', '.vite/manifest.json' ] as $file ) {
            @unlink( $this->dir . '/' . $file );
        }
        @rmdir( $this->dir . '/.vite' );
        @rmdir( $this->dir );
    }

    protected function write( string $file, array $data ): void
    {
        if ( ! is_dir( dirname( $this->dir . '/' . $file ) ) ) {
            mkdir( dirname( $this->dir . '/' . $file ), 0777, true );
        }
        file_put_contents( $this->dir . '/' . $file, json_encode( $data ) );
    }

    protected function build_manifest(): array
    {
        return [
            'src/main.js' => [
                'file'           => 'assets/main-abc.js',
                'isEntry'        => true,
                'imports'        => [ '_shared-1.js' ],
                'dynamicImports' => [ 'src/lazy.js' ],
                'css'            => [ 'assets/main-abc.css' ],
            ],
            '_shared-1.js' => [
                'file'    => 'assets/shared-1.js',
                'imports' => [ '_deep-2.js', 'src/main.js' ],
                'css'     => [ 'assets/shared-1.css' ],
            ],
            '_deep-2.js' => [
                'file' => 'assets/deep-2.js',
                'css'  => [ 'assets/deep-2.css', 'assets/shared-1.css' ],
            ],
            'src/lazy.js' => [
                'file' => 'assets/lazy.js',
                'css'  => [ 'assets/lazy.css' ],
            ],
        ];
    }

    public function test_entry_files_include_css_of_static_imports_only(): void
    {
        $manifest = new Manifest( $this->dir, $this->build_manifest() );

        $files = $manifest->entry_files( 'src/main.js' );

        $this->assertSame( 'assets/main-abc.js', $files['js'] );
        $this->assertSame( [ 'assets/deep-2.css', 'assets/shared-1.css', 'assets/main-abc.css' ], $files['css'] );
        $this->assertSame( [ 'assets/shared-1.js', 'assets/deep-2.js' ], $files['imports'] );
    }

    public function test_unknown_entry_throws(): void
    {
        $this->expectException( ViteException::class );
        ( new Manifest( $this->dir, $this->build_manifest() ) )->entry_files( 'src/missing.js' );
    }

    public function test_reads_the_vite_5_manifest_location(): void
    {
        $this->write( '.vite/manifest.json', $this->build_manifest() );

        $this->assertFalse( Manifest::for_dir( $this->dir )->is_dev() );
        $this->assertSame( 'assets/main-abc.js', Manifest::for_dir( $this->dir )->entry_files( 'src/main.js' )['js'] );
    }

    public function test_enqueues_a_production_entry_as_a_module_with_its_styles(): void
    {
        $dir = WP_PLUGIN_DIR . '/my-plugin/dist';
        $manifest = new Manifest( $dir, $this->build_manifest() );
        $this->inject( $dir, $manifest );

        $handles = enqueue_asset( $dir, 'src/main.js', [
            'handle'       => 'my-plugin',
            'dependencies' => [ 'wp-i18n' ],
            'in-footer'    => true,
            'strategy'     => 'async',
        ] );

        $this->assertSame( [ 'scripts' => [ 'my-plugin' ], 'styles' => [ 'my-plugin', 'my-plugin-1', 'my-plugin-2' ] ], $handles );

        $script = $GLOBALS['wp_stub']['scripts']['my-plugin'];
        $this->assertSame( 'https://example.test/wp-content/plugins/my-plugin/dist/assets/main-abc.js', $script['src'] );
        $this->assertSame( [ 'wp-i18n' ], $script['deps'] );
        $this->assertSame( [ 'in_footer' => true, 'strategy' => 'async' ], $script['args'] );
        $this->assertSame( 'https://example.test/wp-content/plugins/my-plugin/dist/assets/main-abc.css', $GLOBALS['wp_stub']['styles']['my-plugin-2']['src'] );
        $this->assertContains( 'script:my-plugin', $GLOBALS['wp_stub']['enqueued'] );
        $this->assertContains( 'style:my-plugin-1', $GLOBALS['wp_stub']['enqueued'] );

        $tag = "<script id=\"my-plugin-js-extra\">var x = {};</script>\n<script type='text/javascript' src='https://example.test/main.js' id='my-plugin-js'></script>";
        $this->assertSame(
            "<script id=\"my-plugin-js-extra\">var x = {};</script>\n<script type=\"module\" src='https://example.test/main.js' id='my-plugin-js'></script>",
            Vite::module_tag( $tag, 'my-plugin' )
        );
        $this->assertSame( '<script src="x.js"></script>', Vite::module_tag( '<script src="x.js"></script>', 'other' ) );
    }

    public function test_css_only_registers_just_the_styles(): void
    {
        $dir = WP_CONTENT_DIR . '/themes/my-theme/dist';
        $this->inject( $dir, new Manifest( $dir, $this->build_manifest() ) );

        $handles = Vite::register( $dir, 'src/main.js', [ 'handle' => 'theme', 'css_only' => true, 'css_media' => 'print' ] );

        $this->assertSame( [], $handles['scripts'] );
        $this->assertSame( 'https://example.test/wp-content/themes/my-theme/dist/assets/deep-2.css', $GLOBALS['wp_stub']['styles']['theme']['src'] );
        $this->assertSame( 'print', $GLOBALS['wp_stub']['styles']['theme']['media'] );
    }

    public function test_loads_from_the_dev_server_while_it_runs(): void
    {
        $this->write( 'vite-dev-server.json', [ 'base' => '/', 'origin' => 'http://localhost:5174', 'port' => 5174 ] );
        $this->write( 'manifest.json', $this->build_manifest() );

        $handles = enqueue_asset( $this->dir, 'src/main.js', [ 'handle' => 'my-plugin' ] );

        $this->assertSame( [ 'scripts' => [ 'my-plugin' ], 'styles' => [] ], $handles );
        $this->assertSame( 'http://localhost:5174/@vite/client', $GLOBALS['wp_stub']['scripts']['vite-client']['src'] );
        $this->assertSame( 'http://localhost:5174/src/main.js', $GLOBALS['wp_stub']['scripts']['my-plugin']['src'] );
        $this->assertSame( [ 'vite-client' ], $GLOBALS['wp_stub']['scripts']['my-plugin']['deps'] );
        $this->assertStringContainsString( 'type="module"', Vite::module_tag( '<script src="http://localhost:5174/@vite/client"></script>', 'vite-client' ) );
    }

    public function test_dev_server_url_without_an_origin_uses_the_port_and_base(): void
    {
        $manifest = new Manifest( $this->dir, [], [ 'base' => '/build/', 'origin' => '', 'port' => 3000 ] );

        $this->assertSame( 'http://localhost:3000/build/', $manifest->dev_server_url() );
    }

    public function test_a_missing_manifest_returns_null(): void
    {
        $this->assertNull( enqueue_asset( $this->dir, 'src/main.js' ) );
        $this->assertSame( [], $GLOBALS['wp_stub']['enqueued'] );
    }

    public function test_a_directory_outside_wordpress_needs_a_url(): void
    {
        $dir = '/opt/elsewhere/dist';
        $this->inject( $dir, new Manifest( $dir, $this->build_manifest() ) );

        $this->assertNull( Vite::register( $dir, 'src/main.js' ) );

        $handles = Vite::register( $dir, 'src/main.js', [ 'url' => 'https://cdn.test/dist/' ] );
        $this->assertSame( [ 'src-main-js' ], $handles['scripts'] );
        $this->assertSame( 'https://cdn.test/dist/assets/main-abc.js', $GLOBALS['wp_stub']['scripts']['src-main-js']['src'] );
    }

    /**
     * Put a manifest in the per-request cache for a directory that doesn't exist on disk.
     */
    protected function inject( string $dir, Manifest $manifest ): void
    {
        $loaded = new \ReflectionProperty( Manifest::class, 'loaded' );
        $loaded->setAccessible( true );
        $loaded->setValue( null, [ rtrim( $dir, '/' ) => $manifest ] );
    }
}
