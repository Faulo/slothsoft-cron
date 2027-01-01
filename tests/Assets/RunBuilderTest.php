<?php
declare(strict_types = 1);

namespace Slothsoft\Cron\Assets;

use DOMDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Slothsoft\Core\FileSystem;
use Slothsoft\Core\ServerEnvironment;
use Slothsoft\Farah\FarahUrl\FarahUrl;
use Slothsoft\Farah\FarahUrl\FarahUrlArguments;
use Slothsoft\Farah\Module\Asset\AssetInterface;
use Slothsoft\Farah\Module\Module;
use Symfony\Component\Process\Process;

final class RunBuilderTest extends TestCase {
    private const FIXTURE_REF = 'farah://slothsoft@cron-test/instructions';
    
    public function testMissingParameterException(): void {
        $asset = $this->createStub(AssetInterface::class);
        $this->expectException(InvalidArgumentException::class);
        (new RunBuilder())->buildExecutableStrategies($asset, FarahUrlArguments::createEmpty());
    }
    
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[TestWith([''])]
    #[TestWith(['?ref='])]
    public function testRunWithoutInstructionsExposesMetadataButRejectsExecution(string $query): void {
        $url = FarahUrl::createFromReference('farah://slothsoft@cron/run' . $query);
        $result = Module::resolveToResult($url);
        self::assertSame('farah-slothsoft-cron-run.txt', $result->lookupFileName());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('non-empty ref');
        iterator_to_array($result->lookupChunkWriter()->toChunks());
    }
    
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRunAssetStreamsLogsAndProducesJobOutput(): void {
        $directory = temp_dir('cron-run-test');
        ServerEnvironment::setCacheDirectory($directory);
        ServerEnvironment::setLogDirectory($directory);
        ServerEnvironment::setDataDirectory($directory);
        try {
            $destination = self::writeFixture($directory);
            Module::registerWithXmlManifestAndDefaultAssets('slothsoft@cron-test', $directory);
            $url = FarahUrl::createFromReference('farah://slothsoft@cron/run?ref=' . rawurlencode(self::FIXTURE_REF));
            $result = Module::resolveToResult($url);
            self::assertFalse($result->lookupIsBufferable());
            self::assertSame('farah-slothsoft-cron-test-instructions.txt', $result->lookupFileName());
            self::assertSame('text/plain', $result->lookupMimeType());
            foreach (['../example-cron?mode=TEST', 'farah://slothsoft@cron/example-cron?mode=TEST'] as $reference) {
                $otherUrl = FarahUrl::createFromReference('farah://slothsoft@cron/run?ref=' . rawurlencode($reference));
                self::assertSame('farah-slothsoft-cron-example-cron-mode-test.txt', Module::resolveToResult($otherUrl)->lookupFileName());
            }
            $chunks = iterator_to_array($result->lookupChunkWriter()->toChunks(), false);
            self::assertCount(2, $chunks);
            self::assertStringContainsString('Prepared to execute Cron fixture!', $chunks[0]);
            self::assertStringContainsString('Updated file', $chunks[1]);
            self::assertSame('Cron fixture output', file_get_contents($destination));
        } finally {
            FileSystem::removeDir($directory);
        }
    }
    
    public function testHttpClientReceivesLogBeforeJobFinishes(): void {
        $directory = temp_dir('cron-run-http-test');
        $server = null;
        $client = null;
        try {
            $destination = self::writeFixture($directory);
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($socket);
            $address = stream_socket_get_name($socket, false);
            fclose($socket);
            self::assertIsString($address);
            
            $root = dirname(__DIR__, 2);
            $server = new Process([
                PHP_BINARY, '-d', 'output_buffering=4096', '-d', 'zlib.output_compression=0',
                '-S', $address, $root . '/test-files/cron-run-router.php'
            ], $root, ['CRON_RUN_HTTP_FIXTURE' => $directory]);
            $server->start();
            self::waitForServer($server, $address);
            
            $url = 'http://' . $address . '/slothsoft@cron/run?ref=' . rawurlencode(self::FIXTURE_REF);
            $context = stream_context_create([
                'http' => ['timeout' => 5, 'header' => "Accept-Encoding: gzip\r\nConnection: close\r\n"]
            ]);
            $client = fopen($url, 'rb', false, $context);
            self::assertIsResource($client);
            stream_set_timeout($client, 5);
            
            $headers = stream_get_meta_data($client)['wrapper_data'] ?? [];
            self::assertIsArray($headers);
            $headerText = implode("\n", $headers);
            self::assertMatchesRegularExpression('/^HTTP\/1\.1 200\b/m', $headerText);
            self::assertMatchesRegularExpression('/^content-type: text\/plain; charset=UTF-8$/mi', $headerText);
            self::assertMatchesRegularExpression('/^content-disposition: inline; filename="farah-slothsoft-cron-test-instructions\.txt";/mi', $headerText);
            self::assertMatchesRegularExpression('/^x-accel-buffering: no$/mi', $headerText);
            self::assertDoesNotMatchRegularExpression('/^content-(encoding|length):/mi', $headerText);
            
            $deadline = hrtime(true) + 5_000_000_000;
            while (! is_file($directory . '/started') && hrtime(true) < $deadline) {
                usleep(10_000);
                clearstatcache();
            }
            self::assertFileExists($directory . '/started');
            $firstLine = fgets($client);
            self::assertIsString($firstLine);
            self::assertStringContainsString('Prepared to execute Cron fixture!', $firstLine);
            self::assertFileDoesNotExist($destination);
            
            self::assertTrue(touch($directory . '/continue'));
            $remaining = stream_get_contents($client);
            self::assertIsString($remaining);
            self::assertStringContainsString('Updated file', $remaining);
            self::assertFalse(stream_get_meta_data($client)['timed_out']);
            self::assertSame('Cron fixture output', file_get_contents($destination));
        } finally {
            touch($directory . '/continue');
            if (is_resource($client)) {
                fclose($client);
            }
            $server?->stop(1);
            FileSystem::removeDir($directory);
        }
    }
    
    private static function waitForServer(Process $server, string $address): void {
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $connection = @stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 0.1);
            if (is_resource($connection)) {
                fclose($connection);
                return;
            }
            usleep(10_000);
        } while ($server->isRunning() && hrtime(true) < $deadline);
        self::fail('HTTP server did not start: ' . $server->getErrorOutput());
    }
    
    private static function writeFixture(string $directory): string {
        $destination = $directory . DIRECTORY_SEPARATOR . 'result.txt';
        $script = dirname(__DIR__, 2) . '/test-files/cron-run.php';
        file_put_contents($directory . '/manifest.xml', <<<'XML'
            <assets xmlns="http://schema.slothsoft.net/farah/module" version="1.1">
                <resource name="instructions" type="application/xml" />
            </assets>
            XML
        );
        $namespace = 'http://schema.slothsoft.net/cron/instructions';
        $instructions = new DOMDocument();
        $root = $instructions->createElementNS($namespace, 'instructions');
        $root->setAttribute('version', '0.1');
        $instructions->appendChild($root);
        $job = $instructions->createElementNS($namespace, 'update');
        $root->appendChild($job);
        $attributes = [
            'type' => 'php',
            'active' => '1',
            'name' => 'Cron fixture',
            'source-uri' => $script,
            'dest-path' => $destination,
            'copy-cmd' => '',
            'success-cmd' => '',
            'success-php' => ''
        ];
        foreach ($attributes as $name => $value) {
            $job->setAttribute($name, $value);
        }
        $instructions->save($directory . '/instructions.xml');
        return $destination;
    }
}
