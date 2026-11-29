<?php

declare(strict_types=1);

namespace LaraGram\Server\Websocket;

use LaraGram\Server\Http\HttpFile;
use LaraGram\Server\Http\HttpReaderException;
use LaraGram\Server\Http\JsonScanner;
use LaraGram\Server\Http\RequestReader;

/**
 * A Bot API request sent over a subscription:
 * {"id": …, "method": "…", "body": {…}}, plus "files" in an upload.
 */
final class Request
{
    /**
     * @param string|null $id the raw JSON of "id", echoed in the response; null for a request that wants none
     * @param list<array{0: string, 1: string}> $args the parameters of "body", read as an application/json request body
     * @param list<HttpFile> $files
     * @param array{0: int, 1: string}|null $error the error code and description of an invalid request
     */
    public function __construct(
        public readonly ?string $id,
        public readonly string $method,
        public readonly array $args,
        public readonly array $files = [],
        public readonly ?array $error = null,
    ) {
    }

    public static function invalid(?string $id, string $description, int $code = 400): self
    {
        return new self($id, '', [], [], [$code, $description]);
    }

    /**
     * The top-level fields of a request object: the raw JSON of "id", "body"
     * and "files", and the decoded "method".
     *
     * @return array{id: string|null, method: string|null, body: string|null, files: string|null}
     *
     * @throws HttpReaderException
     */
    public static function envelope(string $json): array
    {
        $fields = ['id' => null, 'method' => null, 'body' => null, 'files' => null];

        $parser = new JsonScanner($json);
        $parser->skipWhitespaces();
        if (!$parser->trySkip('{')) {
            throw new HttpReaderException(400, 'Bad Request: request must be a JSON object');
        }
        while (true) {
            $parser->skipWhitespaces();
            if ($parser->trySkip('}')) {
                $parser->skipWhitespaces();
                if (!$parser->isEmpty()) {
                    throw new HttpReaderException(400, 'Bad Request: unexpected data after object end');
                }

                return $fields;
            }

            $key = $parser->decodeString('Bad Request: can\'t parse field name: ');
            $parser->skipWhitespaces();
            if (!$parser->trySkip(':')) {
                throw new HttpReaderException(400, 'Bad Request: can\'t parse object, \':\' expected');
            }
            $parser->skipWhitespaces();
            if ($key === 'method' && $parser->peek() === '"') {
                $fields['method'] = $parser->decodeString('Bad Request: can\'t parse method: ');
            } else {
                $value = $parser->rawValue('Bad Request: can\'t parse field "'.$key.'": ');
                if (array_key_exists($key, $fields)) {
                    $fields[$key] = $value;
                }
            }

            $parser->skipWhitespaces();
            if ($parser->peek() !== '}' && !$parser->trySkip(',')) {
                throw new HttpReaderException(400, 'Bad Request: expected next field or object end');
            }
        }
    }

    /**
     * A request from the raw fields of its object.
     *
     * @param array{id: string|null, method: string|null, body: string|null, files: string|null} $fields
     * @param list<HttpFile> $files
     */
    public static function fromEnvelope(array $fields, string $tempDirectory, array $files = []): self
    {
        $id = $fields['id'];
        if ($fields['method'] === null || $fields['method'] === '') {
            return self::invalid($id, 'Bad Request: method is not specified');
        }

        $args = [];
        $body = $fields['body'];
        if ($body !== null && $body !== 'null') {
            if (ltrim($body)[0] !== '{') {
                return self::invalid($id, 'Bad Request: body must be a JSON object');
            }
            try {
                // the parameters as the JSON body of an HTTP request carries them
                $args = (new RequestReader($tempDirectory))
                    ->read('/', [['content-type', 'application/json']], $body)['args'];
            } catch (HttpReaderException $e) {
                return self::invalid($id, $e->getMessage(), $e->getCode());
            }
        }

        return new self($id, $fields['method'], $args, $files);
    }
}
