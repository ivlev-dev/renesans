<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

enum HeaderBlockType: string
{
    case Headers = 'headers';
    case PushPromise = 'push-promise';
}
