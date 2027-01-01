<?php

/*
	Renders index.php end to end with Facebook's network responses faked.
	The cache, the SDK's response parsing and the page itself are the real ones.

	Run after `composer install`:  php test/page.test.php
*/

$root = dirname( __DIR__ );

// Child process: render the page copied into the given folder
if ( isset( $argv[1] ) ) {
	parse_str( $argv[2], $_GET );
	$_SERVER['HTTP_HOST'] = 'localhost';
	require $argv[1] . '/index.php';
	exit;
}

$dir = sys_get_temp_dir() . '/fb-live-page-test-' . getmypid();
mkdir( $dir . '/vendor', 0777, true );
mkdir( $dir . '/cache' );

copy( $root . '/index.php', $dir . '/index.php' );
copy( $root . '/helpers.php', $dir . '/helpers.php' );
file_put_contents( $dir . '/vendor/autoload.php', '<?php require ' . var_export( $root . '/vendor/autoload.php', true ) . ';' );
file_put_contents( $dir . '/config.php', '<?php define("FB_APP_ID","1"); define("FB_APP_SECRET","s"); define("FB_PAGE","defaultpage");' );

// The real class, renamed, with only its two network calls replaced
$class = str_replace( 'class GetFacebookLiveStream', 'class RealStream', file_get_contents( $root . '/GetFacebookLiveStream.php' ), $renamed );
file_put_contents( $dir . '/RealStream.php', $class );
file_put_contents( $dir . '/GetFacebookLiveStream.php', <<<'PHP'
<?php
require __DIR__ . '/RealStream.php';

class FakeGraph {
	function get( $path ) {
		file_put_contents( __DIR__ . '/requests.log', $path . "\n", FILE_APPEND );
		$request = new Facebook\FacebookRequest( new Facebook\FacebookApp( '1', 's' ), 't', 'GET', $path );
		$response = new Facebook\FacebookResponse( $request, file_get_contents( __DIR__ . '/response.json' ), 200 );
		if ( $response->isError() ) throw $response->getThrownException();
		return $response;
	}
}

class GetFacebookLiveStream extends RealStream {
	public function requestFacebookToken() {
		$token = new stdClass();
		$token->objectResponse = (object) array( 'access_token' => 't' );
		return $token;
	}
	public function requestFacebookResource( $path ) {
		$this->fb = new FakeGraph();
		return parent::requestFacebookResource( $path );
	}
}
PHP
);

$script = '<script>alert(1)</script>';
$video = json_encode( array( 'data' => array( array(
	'id' => '1',
	'live_status' => 'LIVE',
	'description' => '</pre>' . $script,
	'picture' => 'https://example.com/p.jpg?"' . $script,
	'from' => array( 'name' => 'Page', 'id' => '9' ),
	'created_time' => '2026-12-01T00:00:00+0000',
	'permalink_url' => '/p/videos/1/"' . $script,
	'format' => array( array( 'width' => 640, 'height' => 360 ) ),
) ) ) );

function render( $query, $json ) {
	global $dir;
	file_put_contents( $dir . '/response.json', $json );
	file_put_contents( $dir . '/requests.log', '' );
	// PHP 8 deprecation notices from the old Facebook SDK are not what is being tested
	$command = array( PHP_BINARY, '-d', 'date.timezone=UTC', '-d', 'display_errors=1', '-d', 'error_reporting=' . ( E_ALL & ~E_DEPRECATED ), __FILE__, $dir, $query );
	exec( implode( ' ', array_map( 'escapeshellarg', $command ) ) . ' 2>&1', $lines, $exit );
	return array( 'html' => implode( "\n", $lines ), 'exit' => $exit, 'requests' => file( $dir . '/requests.log', FILE_IGNORE_NEW_LINES ) );
}

$failed = 0;
function check( $name, $ok ) {
	global $failed;
	if ( !$ok ) $failed++;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . "\n";
}

check( 'class could be wrapped for the test', $renamed === 1 );

$page = render( 'stream=somepage', $video );
check( 'page renders to the end', $page['exit'] === 0 && strpos( $page['html'], '</html>' ) !== false );
check( 'page prints no PHP errors', !preg_match( '/(Warning|Notice|Fatal error|Parse error):/', $page['html'] ) );
check( 'embeds the live video', strpos( $page['html'], 'plugins/video.php?href=' ) !== false );
check( 'asks for the page\'s videos', count( $page['requests'] ) === 1 && strpos( $page['requests'][0], '/somepage/videos?fields=' ) === 0 );
check( 'video details are escaped', strpos( $page['html'], $script ) === false );

$page = render( 'stream=somepage', $video );
check( 'second load comes from the cache', $page['exit'] === 0 && count( $page['requests'] ) === 0 && strpos( $page['html'], '</html>' ) !== false );

$page = render( 'stream=' . rawurlencode( '"\'>' . $script ), $video );
check( 'search box value is escaped', strpos( $page['html'], $script ) === false && strpos( $page['html'], 'value="&quot;&#039;&gt;&lt;script&gt;' ) !== false );

$page = render( 'stream=' . rawurlencode( 'me/accounts?fields=access_token&x=' ), $video );
check( 'visitor cannot rewrite the Graph request', count( $page['requests'] ) === 1 && strpos( $page['requests'][0], '/me%2Faccounts%3Ffields%3Daccess_token%26x%3D/videos?fields=live_status' ) === 0 );

$page = render( 'stream=' . rawurlencode( 'https://www.facebook.com/caf%C3%A9/' ), $video );
check( 'encoded page URL is not encoded twice', count( $page['requests'] ) === 1 && strpos( $page['requests'][0], '/caf%C3%A9/videos?' ) === 0 );

$page = render( 'stream[]=x', $video );
check( 'array value falls back to the default page', count( $page['requests'] ) === 1 && strpos( $page['requests'][0], '/defaultpage/videos?' ) === 0 && !preg_match( '/(Warning|Notice|Fatal error):/', $page['html'] ) );

$page = render( 'stream=bad', json_encode( array( 'error' => array( 'message' => 'Unknown alias: ' . $script, 'type' => 'OAuthException', 'code' => 803 ) ) ) );
check( 'Graph error is shown and escaped', strpos( $page['html'], 'Graph returned an error: Unknown alias: &lt;script&gt;' ) !== false && strpos( $page['html'], $script ) === false );

foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $file ) {
	$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
}
rmdir( $dir );

echo $failed ? "$failed failed\n" : "all passed\n";
exit( $failed ? 1 : 0 );
