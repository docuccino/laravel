<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Webhooks\ShortNames;

use Docuccino\Attributes\Response;
use Docuccino\Attributes\Webhook;
use Workbench\App\Data\WidgetData;
use Workbench\App\Enums\FormChannel;

/** Sends a `WidgetData` and is answered with a `FormChannel`, each named as this file imports it. */
#[Webhook('channel.opened', payload: 'WidgetData')]
#[Response(status: 202, type: 'FormChannel')]
final readonly class ChannelOpened {}
