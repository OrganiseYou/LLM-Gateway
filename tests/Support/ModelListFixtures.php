<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Support;

use DirectoryIterator;
use OrganiseYou\LlmGateway\Transport\HttpResponse;
use RuntimeException;

/**
 * The hand-written model lists of tests/fixtures/model-lists, one per row of the table in docs/design/adapters.md,
 * section 10. Its README says what each file shows.
 */
final class ModelListFixtures
{
    /**
     * The file as a successful response with this status.
     */
    public static function response(string $file, int $status = 200): HttpResponse
    {
        return new HttpResponse($status, ['Content-Type' => 'application/json'], self::read($file));
    }

    /**
     * The text of the file.
     */
    public static function read(string $file): string
    {
        if (preg_match('/^[a-z0-9-]+\.json$/D', $file) !== 1) {
            throw new RuntimeException('A fixture of the model lists is named in small letters and ends in .json.');
        }

        $content = file_get_contents(self::folder() . '/' . $file);
        if ($content === false) {
            throw new RuntimeException('The fixture ' . $file . ' could not be read.');
        }

        return $content;
    }

    /**
     * The names of the answer files in the folder, sorted.
     *
     * @return list<string>
     */
    public static function files(): array
    {
        $files = [];
        foreach (new DirectoryIterator(self::folder()) as $entry) {
            if ($entry->isFile() && str_ends_with($entry->getFilename(), '.json')) {
                $files[] = $entry->getFilename();
            }
        }
        sort($files);

        return $files;
    }

    private static function folder(): string
    {
        return dirname(__DIR__) . '/fixtures/model-lists';
    }
}
