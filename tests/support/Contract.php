<?php
declare(strict_types=1);

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * A3 contract tests: checks a value against a schema in contract/openapi.json (OpenAPI 3.1,
 * whose schemas are JSON Schema 2020-12) with opis/json-schema (a dev package only).
 */
final class Contract
{
    public const FILE = __DIR__ . '/../../contract/openapi.json';
    private const URI = 'https://contract.backroom.test/openapi.json';
    private static ?Validator $validator = null;

    /** The contract as an array. */
    public static function document(): array
    {
        return json_decode((string) file_get_contents(self::FILE), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Null when $value matches components/schemas/$schema, else what is wrong. */
    public static function errors(mixed $value, string $schema): ?string
    {
        if (self::$validator === null) {
            self::$validator = new Validator();
            self::$validator->resolver()->registerRaw((string) file_get_contents(self::FILE), self::URI);
        }
        $data = json_decode(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $result = self::$validator->validate($data, self::URI . '#/components/schemas/' . $schema);
        return $result->isValid() ? null : json_encode((new ErrorFormatter())->format($result->error()), JSON_UNESCAPED_SLASHES);
    }
}
