<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Tests\Unit;

use GouveaTech\Storage\Exception\InvalidConfigurationException;
use GouveaTech\Storage\Exception\UploadRejectedException;
use GouveaTech\Storage\Local\LocalStorage;
use GouveaTech\Storage\Tests\Support\TempDir;
use GouveaTech\Storage\Upload\ScanVerdict;
use GouveaTech\Storage\Upload\UploadCandidate;
use GouveaTech\Storage\Upload\UploadHandler;
use GouveaTech\Storage\Upload\UploadPolicy;
use GouveaTech\Storage\Upload\UploadRejection;
use GouveaTech\Storage\Upload\UploadScannerInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;

final class UploadHandlerTest extends TestCase
{
    private const PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\xff\xff?\x00\x05\xfe\x02\xfe\xdc\xccY\xe7\x00\x00\x00\x00IEND\xaeB`\x82";

    private string $root;
    private LocalStorage $storage;

    protected function setUp(): void
    {
        if (!class_exists(\finfo::class)) {
            self::markTestSkipped('ext-fileinfo is required.');
        }
        $this->root = TempDir::create();
        $this->storage = new LocalStorage($this->root);
    }

    protected function tearDown(): void
    {
        TempDir::remove($this->root);
    }

    private function upload(string $bytes, ?string $name, int $error = UPLOAD_ERR_OK, ?string $clientType = 'image/png'): UploadedFileInterface
    {
        $stream = (new Psr17Factory())->createStream($bytes);

        return new UploadedFile($stream, strlen($bytes), $error, $name, $clientType);
    }

    /** @return list<string> */
    private function stored(): array
    {
        return array_map(static fn ($f): string => $f->path->value(), $this->storage->list()->files);
    }

    private function reject(UploadHandler $handler, UploadedFileInterface $file, UploadRejection $reason): void
    {
        try {
            $handler->handle($file, $this->storage);
            self::fail('upload accepted, expected ' . $reason->value);
        } catch (UploadRejectedException $rejected) {
            self::assertSame($reason, $rejected->reason);
        }
        self::assertSame([], $this->stored(), 'a rejected upload must leave nothing behind');
    }

    public function testAcceptsRealImageAndStoresUnderServerGeneratedName(): void
    {
        $result = (new UploadHandler(UploadPolicy::images()))->handle($this->upload(self::PNG, '../../Holiday Photo.PNG'), $this->storage, 'avatars');
        self::assertMatchesRegularExpression('#\Aavatars/[0-9a-f]{32}\.png\z#', $result->path->value());
        self::assertSame('image/png', $result->mimeType);
        self::assertSame(hash('sha256', self::PNG), $result->sha256);
        self::assertSame(self::PNG, $this->storage->read($result->path));
        self::assertSame('Holiday Photo.PNG', $result->clientFilename);
        self::assertStringNotContainsString('Holiday', $result->path->value());
    }

    public function testBrowserDeclaredTypeIsIgnored(): void
    {
        // A PHP script announced as an image: the bytes say text, not PNG.
        $this->reject(new UploadHandler(UploadPolicy::images()), $this->upload("<?php system(\$_GET['c']);", 'shell.png', clientType: 'image/png'), UploadRejection::TypeNotAllowed);
    }

    public function testExtensionMustMatchTheRealContent(): void
    {
        $this->reject(new UploadHandler(UploadPolicy::images()), $this->upload(self::PNG, 'photo.jpg'), UploadRejection::TypeExtensionMismatch);
        $this->reject(new UploadHandler(UploadPolicy::images()), $this->upload(self::PNG, 'photo.php'), UploadRejection::ExtensionNotAllowed);
        $this->reject(new UploadHandler(UploadPolicy::images()), $this->upload(self::PNG, 'photo'), UploadRejection::ExtensionNotAllowed);
        $this->reject(new UploadHandler(UploadPolicy::images()), $this->upload(self::PNG, null), UploadRejection::ExtensionNotAllowed);
    }

    public function testDoubleExtensionsOnlyUseTheLastOne(): void
    {
        $this->reject(new UploadHandler(UploadPolicy::images()), $this->upload(self::PNG, 'photo.png.php'), UploadRejection::ExtensionNotAllowed);
        $result = (new UploadHandler(UploadPolicy::images()))->handle($this->upload(self::PNG, 'photo.php.png'), $this->storage);
        self::assertStringEndsWith('.png', $result->path->value());
    }

    public function testRelaxedPolicyStillNeverUsesTheClientExtension(): void
    {
        $policy = new UploadPolicy(['png' => ['image/png']], requireExtensionMatch: false);
        $result = (new UploadHandler($policy))->handle($this->upload(self::PNG, 'anything.exe'), $this->storage);
        self::assertStringEndsWith('.png', $result->path->value());
    }

    public function testEmptyFilesAndUploadErrorsAreRefused(): void
    {
        $handler = new UploadHandler(UploadPolicy::images());
        $this->reject($handler, $this->upload('', 'a.png'), UploadRejection::Empty);
        $this->reject($handler, $this->upload('', 'a.png', UPLOAD_ERR_NO_FILE), UploadRejection::TransportError);
        $this->reject($handler, $this->upload(self::PNG, 'a.png', UPLOAD_ERR_PARTIAL), UploadRejection::TransportError);
        $this->reject($handler, $this->upload(self::PNG, 'a.png', UPLOAD_ERR_INI_SIZE), UploadRejection::TooLarge);
    }

    public function testSizeLimitUsesTheRealBytesNotTheDeclaredSize(): void
    {
        $handler = new UploadHandler(UploadPolicy::images(maxBytes: 100));
        $this->reject($handler, $this->upload(self::PNG . str_repeat("\0", 200), 'a.png'), UploadRejection::TooLarge);
        // The declared size lies (10) but the stream carries more.
        $liar = new UploadedFile((new Psr17Factory())->createStream(self::PNG . str_repeat("\0", 500)), 10, UPLOAD_ERR_OK, 'a.png', 'image/png');
        $this->reject($handler, $liar, UploadRejection::TooLarge);
    }

    public function testNonSeekableOrFailingStreamsAreHandled(): void
    {
        $handler = new UploadHandler(UploadPolicy::images());
        $broken = new class () implements UploadedFileInterface {
            public function getStream(): \Psr\Http\Message\StreamInterface
            {
                throw new \RuntimeException('disk gone');
            }

            public function moveTo(string $targetPath): void
            {
            }

            public function getSize(): int
            {
                return 10;
            }

            public function getError(): int
            {
                return UPLOAD_ERR_OK;
            }

            public function getClientFilename(): string
            {
                return 'a.png';
            }

            public function getClientMediaType(): string
            {
                return 'image/png';
            }
        };
        $this->reject($handler, $broken, UploadRejection::Unreadable);
    }

    public function testScannerRejectionAndFailureBothFailClosed(): void
    {
        $reject = new class () implements UploadScannerInterface {
            public function scan($stream, UploadCandidate $candidate): ScanVerdict
            {
                return ScanVerdict::Rejected;
            }
        };
        $explode = new class () implements UploadScannerInterface {
            public function scan($stream, UploadCandidate $candidate): ScanVerdict
            {
                throw new \RuntimeException('scanner offline');
            }
        };
        $types = ['png' => ['image/png']];
        $this->reject(new UploadHandler(new UploadPolicy($types, scanner: $reject)), $this->upload(self::PNG, 'a.png'), UploadRejection::ScannerRejected);
        $this->reject(new UploadHandler(new UploadPolicy($types, scanner: $explode)), $this->upload(self::PNG, 'a.png'), UploadRejection::ScannerFailed);
    }

    public function testScannerSeesTheCompleteContentAndTrustedCandidate(): void
    {
        $seen = new class () implements UploadScannerInterface {
            public ?string $content = null;
            public ?UploadCandidate $candidate = null;

            public function scan($stream, UploadCandidate $candidate): ScanVerdict
            {
                $this->content = (string) stream_get_contents($stream);
                $this->candidate = $candidate;

                return ScanVerdict::Clean;
            }
        };
        (new UploadHandler(new UploadPolicy(['png' => ['image/png']], scanner: $seen)))->handle($this->upload(self::PNG, 'a.png'), $this->storage);
        self::assertSame(self::PNG, $seen->content);
        self::assertSame('image/png', $seen->candidate?->detectedMimeType);
    }

    public function testPolicyRefusesExecutableExtensionsAndBadConfiguration(): void
    {
        foreach ([['php' => ['text/x-php']], ['phar' => ['application/octet-stream']], ['PHP' => ['text/plain']], ['.png' => ['image/png']], ['png' => []], [], ['png' => ['not a type']]] as $allowed) {
            try {
                new UploadPolicy($allowed);
                self::fail('invalid policy accepted');
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSecondUploadOfIdenticalContentGetsADifferentName(): void
    {
        $handler = new UploadHandler(UploadPolicy::images());
        $one = $handler->handle($this->upload(self::PNG, 'a.png'), $this->storage);
        $two = $handler->handle($this->upload(self::PNG, 'a.png'), $this->storage);
        self::assertNotSame($one->path->value(), $two->path->value());
        self::assertCount(2, $this->stored());
    }

    public function testHostileClientNamesAreOnlyReportedSanitized(): void
    {
        $result = (new UploadHandler(UploadPolicy::images()))->handle($this->upload(self::PNG, "..\\..\\evil<script>\x00name.png"), $this->storage);
        self::assertNotNull($result->clientFilename);
        self::assertDoesNotMatchRegularExpression('/[<>\x00\\\\\/]/', $result->clientFilename);
        self::assertMatchesRegularExpression('#\A[0-9a-f]{32}\.png\z#', $result->path->value());
    }
}
