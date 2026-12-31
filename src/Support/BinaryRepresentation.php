<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Support;

/**
 * The one way the adapter says "this endpoint answers with a file or a stream": an opaque `string` body
 * with `format: binary`, under whatever media type the call proves. A download has no structure the code
 * can describe, so the schema says only how to receive it.
 *
 * One nothing states falls back to the {@see ANY_MEDIA_TYPE} range: a file is labelled by the server with what it
 * finds in it, and a callback's body as `text/html`, so naming a type would be a confident wrong answer.
 */
final class BinaryRepresentation
{
    /** A body whose media type nothing named. */
    public const ANY_MEDIA_TYPE = '*/*';

    /**
     * The body schema. `format: binary` is what a client generator reads to hand back bytes or a stream
     * rather than a decoded value.
     *
     * @var array<string, mixed>
     */
    public const SCHEMA = ['type' => 'string', 'format' => 'binary'];
}
