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

use Exception;

class MatrixApiException extends Exception
{
    private string $error_code;

    public function __construct(string $error_code, string $error_message, int $code = 0)
    {
        parent::__construct($error_message, $code);
        $this->setErrorCode($error_code);
    }

    private function setErrorCode(string $error_code): void
    {
        $this->error_code = $error_code;
    }

    public function getErrorCode(): string
    {
        return $this->error_code;
    }
}
