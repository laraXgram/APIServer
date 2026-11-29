<?php

declare(strict_types=1);

namespace LaraGram\Server\Websocket;

use LaraGram\MTProto\Core\Client as MTProtoClient;
use LaraGram\Server\Files\StreamedUpload;
use LaraGram\Server\Http\HttpFile;
use LaraGram\Server\Http\HttpReaderException;
use LaraGram\Server\Http\RequestReader;
use LaraGram\Server\Support\FileName;
use LaraGram\Server\Support\MimeType;

/**
 * A request with uploads, read from a binary message as it arrives: a
 * 4-byte big-endian header size, the header (the request with a "files"
 * list), then the bytes of each file in the order of the list.
 *
 * Each file is written to a temporary file while it arrives, as the files
 * of an HTTP request are, or sent to Telegram while it arrives when the
 * server runs without file storage, so an upload is never held in memory.
 */
final class UploadReader
{
    /** The largest header: as large as the parameters of an HTTP request. */
    private const MAX_HEADER_SIZE = RequestReader::MAX_TOTAL_PARAMETERS_LENGTH;

    private string $buffer = '';

    private int $headerSize = -1;

    /** @var array{id: string|null, method: string|null, body: string|null, files: string|null}|null */
    private ?array $envelope = null;

    /** @var list<array{name: string, filename: string, size: int, mime_type: string}> */
    private array $expected = [];

    private int $fileIndex = 0;

    private int $fileRemaining = 0;

    /** @var resource|null */
    private $handle = null;

    private string $path = '';

    private ?StreamedUpload $stream = null;

    /** @var list<HttpFile> */
    private array $files = [];

    /** @var array{0: int, 1: string}|null */
    private ?array $error = null;

    /**
     * @param (\Closure(): ?MTProtoClient)|null $uploadClient the bot's connection, when files are sent to Telegram while they arrive
     */
    public function __construct(
        private readonly string $tempDirectory,
        private readonly ?\Closure $uploadClient = null,
    ) {
    }

    /**
     * The next bytes of the message.
     */
    public function write(string $chunk): void
    {
        if ($this->error !== null || $chunk === '') {
            return;
        }

        try {
            if ($this->envelope === null) {
                $this->buffer .= $chunk;
                if (!$this->readHeader()) {
                    return;
                }
                $chunk = $this->buffer;
                $this->buffer = '';
            }
            $this->writeFiles($chunk);
        } catch (HttpReaderException $e) {
            $this->fail($e->getCode(), $e->getMessage());
        }
    }

    /**
     * The message ended: the request, or an invalid one with its error.
     */
    public function finish(): Request
    {
        if ($this->error === null) {
            if ($this->envelope === null) {
                $this->fail(400, 'Bad Request: the upload has no header');
            } elseif ($this->fileIndex < count($this->expected)) {
                $this->fail(400, 'Bad Request: the upload is shorter than the sizes of its files');
            }
        }

        $id = $this->envelope['id'] ?? null;
        if ($this->error !== null) {
            return Request::invalid($id, $this->error[1], $this->error[0]);
        }

        $request = Request::fromEnvelope($this->envelope, $this->tempDirectory, $this->files);
        if ($request->error !== null) {
            $this->discard();
        }

        return $request;
    }

    /**
     * Delete what was received: the request was dropped.
     */
    public function discard(): void
    {
        $this->closeCurrent();
        foreach ($this->files as $file) {
            $file->delete();
        }
        $this->files = [];
    }

    /**
     * @throws HttpReaderException
     */
    private function readHeader(): bool
    {
        if ($this->headerSize === -1) {
            if (strlen($this->buffer) < 4) {
                return false;
            }
            $this->headerSize = unpack('N', $this->buffer)[1];
            if ($this->headerSize === 0 || $this->headerSize > self::MAX_HEADER_SIZE) {
                throw new HttpReaderException(400, 'Bad Request: invalid upload header size');
            }
            $this->buffer = substr($this->buffer, 4);
        }
        if (strlen($this->buffer) < $this->headerSize) {
            return false;
        }

        $header = substr($this->buffer, 0, $this->headerSize);
        $this->buffer = substr($this->buffer, $this->headerSize);
        if (!mb_check_encoding($header, 'UTF-8')) {
            throw new HttpReaderException(400, 'Bad Request: the upload header must be UTF-8');
        }
        $this->envelope = Request::envelope($header);
        $this->expected = self::fileList($this->envelope['files']);
        $this->openNext();

        return true;
    }

    /**
     * @return list<array{name: string, filename: string, size: int, mime_type: string}>
     *
     * @throws HttpReaderException
     */
    private static function fileList(?string $json): array
    {
        $list = $json === null ? null : json_decode($json, true);
        if (!is_array($list) || !array_is_list($list) || $list === []) {
            throw new HttpReaderException(400, 'Bad Request: the upload header must have a non-empty "files" array');
        }
        if (count($list) > RequestReader::MAX_FILE_COUNT) {
            throw new HttpReaderException(400, 'Bad Request: too many files');
        }

        $files = [];
        $total = 0;
        foreach ($list as $file) {
            $name = $file['name'] ?? null;
            $size = $file['size'] ?? null;
            if (!is_string($name) || $name === '' || !is_int($size) || $size < 0) {
                throw new HttpReaderException(400, 'Bad Request: each file needs a "name" and a "size"');
            }
            $filename = $file['filename'] ?? $name;
            $mimeType = $file['mime_type'] ?? '';
            if (!is_string($filename) || !is_string($mimeType)) {
                throw new HttpReaderException(400, 'Bad Request: "filename" and "mime_type" must be strings');
            }
            $total += $size;
            if ($total > RequestReader::MAX_CONTENT_SIZE) {
                throw new HttpReaderException(413, 'Request Entity Too Large: the files are too big');
            }
            $files[] = ['name' => $name, 'filename' => $filename, 'size' => $size, 'mime_type' => $mimeType];
        }

        return $files;
    }

    /**
     * @throws HttpReaderException
     */
    private function writeFiles(string $bytes): void
    {
        while ($bytes !== '') {
            if ($this->fileIndex >= count($this->expected)) {
                throw new HttpReaderException(400, 'Bad Request: the upload is longer than the sizes of its files');
            }
            $part = $this->fileRemaining >= strlen($bytes) ? $bytes : substr($bytes, 0, $this->fileRemaining);
            $bytes = strlen($part) === strlen($bytes) ? '' : substr($bytes, strlen($part));
            $this->save($part);
            $this->fileRemaining -= strlen($part);
            if ($this->fileRemaining === 0) {
                $this->closeCurrent(true);
                $this->openNext();
            }
        }
    }

    /**
     * Open the files that come next, completing those that are empty.
     *
     * @throws HttpReaderException
     */
    private function openNext(): void
    {
        while ($this->fileIndex < count($this->expected)) {
            $file = $this->expected[$this->fileIndex];
            $this->open($file['filename']);
            $this->fileRemaining = $file['size'];
            if ($file['size'] > 0) {
                return;
            }
            $this->closeCurrent(true);
        }
    }

    /**
     * HttpReader::open_temp_file, as for the files of an HTTP request.
     *
     * @throws HttpReaderException
     */
    private function open(string $fileName): void
    {
        if ($this->uploadClient !== null) {
            $this->stream = new StreamedUpload($this->uploadClient);

            return;
        }

        $directory = RequestReader::makeTempDirectory($this->tempDirectory, 'tdlib-server-tmp');
        if ($directory !== null) {
            $cleanName = FileName::clean($fileName);
            foreach ([$cleanName === '' ? 'file' : $cleanName, 'file'] as $name) {
                $handle = @fopen($directory.'/'.$name, 'x');
                if ($handle !== false) {
                    @chmod($directory.'/'.$name, 0640);
                    $this->handle = $handle;
                    $this->path = $directory.'/'.$name;

                    return;
                }
            }
            @rmdir($directory);
        }

        throw new HttpReaderException(500, 'Internal Server Error: can\'t create temporary file');
    }

    /**
     * @throws HttpReaderException
     */
    private function save(string $part): void
    {
        if ($this->stream !== null) {
            $this->stream->write($part);

            return;
        }
        if (@fwrite($this->handle, $part) !== strlen($part)) {
            throw new HttpReaderException(500, 'Internal Server Error: can\'t save file part');
        }
    }

    /**
     * Close the current file; complete, it joins the files of the request.
     */
    private function closeCurrent(bool $complete = false): void
    {
        if ($this->stream === null && $this->handle === null) {
            return;
        }

        $file = $this->expected[$this->fileIndex] ?? null;
        if ($this->stream !== null) {
            $this->stream->finish();
            $httpFile = $complete && $file !== null ? new HttpFile($file['name'], $file['filename'], self::contentType($file), $file['size'], '', $this->stream) : null;
            if ($httpFile === null) {
                $this->stream->discard();
            }
            $this->stream = null;
        } else {
            fclose($this->handle);
            $this->handle = null;
            $httpFile = new HttpFile($file['name'] ?? 'file', $file['filename'] ?? 'file', $file !== null ? self::contentType($file) : '', $file['size'] ?? 0, $this->path);
            if (!$complete) {
                $httpFile->delete();
                $httpFile = null;
            }
        }

        if ($httpFile !== null) {
            $this->files[] = $httpFile;
            $this->fileIndex++;
        }
    }

    /**
     * @param array{filename: string, mime_type: string} $file
     */
    private static function contentType(array $file): string
    {
        if ($file['mime_type'] !== '') {
            return $file['mime_type'];
        }
        $extension = pathinfo($file['filename'], PATHINFO_EXTENSION);

        return MimeType::fromExtension(strtolower($extension), 'application/octet-stream');
    }

    private function fail(int $code, string $description): void
    {
        $this->error = [$code, $description];
        $this->buffer = '';
        $this->discard();
    }
}
