<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

/**
 * How the uploader took a file.
 */
enum UploadStatus: int
{
    /** 201: the file is on the Disk. */
    case Stored = 201;

    /** 202: the uploader has the file, but the Disk may show it only a little later. */
    case Accepted = 202;
}
