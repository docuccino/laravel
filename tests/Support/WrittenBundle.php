<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Opis\JsonSchema\Validator;
use stdClass;

/** Holds every bundle a test writes to its format, and each literal in it to JSON Schema. */
final class WrittenBundle
{
    /**
     * What a keyword's value has to be for any reader of JSON Schema 2020-12, written out here because the
     * published meta-schema is not on disk. An object sent as a list is what it is for.
     */
    private const string LITERAL = <<<'JSON'
        {
            "$schema": "https://json-schema.org/draft/2020-12/schema",
            "type": ["object", "boolean"],
            "properties": {
                "$ref": { "type": "string" },
                "type": { "anyOf": [{ "type": "string" }, { "type": "array", "items": { "type": "string" }, "minItems": 1 }] },
                "enum": { "type": "array" },
                "required": { "$ref": "#/$defs/strings" },
                "properties": { "$ref": "#/$defs/map" },
                "patternProperties": { "$ref": "#/$defs/map" },
                "dependentSchemas": { "$ref": "#/$defs/map" },
                "$defs": { "$ref": "#/$defs/map" },
                "dependentRequired": { "type": "object", "additionalProperties": { "$ref": "#/$defs/strings" } },
                "allOf": { "$ref": "#/$defs/list" },
                "anyOf": { "$ref": "#/$defs/list" },
                "oneOf": { "$ref": "#/$defs/list" },
                "prefixItems": { "$ref": "#/$defs/list" },
                "items": { "$ref": "#" },
                "contains": { "$ref": "#" },
                "additionalProperties": { "$ref": "#" },
                "propertyNames": { "$ref": "#" },
                "unevaluatedItems": { "$ref": "#" },
                "unevaluatedProperties": { "$ref": "#" },
                "contentSchema": { "$ref": "#" },
                "not": { "$ref": "#" },
                "if": { "$ref": "#" },
                "then": { "$ref": "#" },
                "else": { "$ref": "#" },
                "discriminator": {
                    "type": "object",
                    "required": ["propertyName"],
                    "properties": { "mapping": { "type": "object", "additionalProperties": { "type": "string" } } }
                }
            },
            "$defs": {
                "map": { "type": "object", "additionalProperties": { "$ref": "#" } },
                "list": { "type": "array", "items": { "$ref": "#" }, "minItems": 1 },
                "strings": { "type": "array", "items": { "type": "string" } }
            }
        }
        JSON;

    public static function checked(string $json): string
    {
        $bundle = json_decode($json);
        $validator = new Validator;
        $draft = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/docs/design/multi-language/facts.schema.json'));
        expect($validator->validate($bundle, $draft)->isValid())->toBeTrue();

        $schema = json_decode(self::LITERAL);
        foreach ((array) $bundle->types as $key => $type) {
            if ($type instanceof stdClass && isset($type->schema)) {
                expect($validator->validate($type->schema, $schema)->isValid())->toBeTrue("types.{$key}.schema is not JSON Schema");
            }
        }

        foreach ([...$bundle->operations, ...($bundle->webhooks ?? [])] as $operation) {
            foreach ($operation->facts as $fact) {
                foreach ([$fact, ...($fact->headers ?? [])] as $holder) {
                    foreach (array_filter([$holder->schema ?? null, $holder->openapi->schema ?? null]) as $literal) {
                        expect($validator->validate($literal, $schema)->isValid())->toBeTrue(($operation->path ?? $operation->name).' has a literal that is not JSON Schema');
                    }
                }
            }
        }

        return $json;
    }
}
