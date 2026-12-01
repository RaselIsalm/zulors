<?php

namespace App\Services\Media\Publication;

use RuntimeException;

final class InvalidChatAttachment extends RuntimeException
{
    public const MESSAGE = 'Uploaded attachment does not match its declared format.';
}
