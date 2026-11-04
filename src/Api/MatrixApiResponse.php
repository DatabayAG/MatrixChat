<?php

/**
 * This file is part of ILIAS, a powerful learning management system
 * published by ILIAS open source e-Learning e.V.
 * ILIAS is licensed with the GPL-3.0,
 * see https://www.gnu.org/licenses/gpl-3.0.en.html
 * You should have received a copy of said license along with the
 * source code, too.
 * If this is not the case or you just want to try ILIAS, you'll find
 * us at:
 * https://www.ilias.de
 * https://github.com/ILIAS-eLearning
 *********************************************************************/

declare(strict_types=1);

namespace ILIAS\Plugin\MatrixChat\Api;

class MatrixApiResponse
{
    public function __construct(private readonly int $status_code, private readonly array $response_data)
    {
    }

    public function getResponseDataValue(string $key): float|array|bool|int|string|null
    {
        return $this->getResponseData()[$key] ?? null;
    }

    public function getStatusCode(): int
    {
        return $this->status_code;
    }

    public function getResponseData(): array
    {
        return $this->response_data;
    }
}
