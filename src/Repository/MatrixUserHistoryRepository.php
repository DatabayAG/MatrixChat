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

namespace ILIAS\Plugin\MatrixChat\Repository;

use DateTime;
use ilDBConstants;
use ilDBInterface;
use ILIAS\Plugin\MatrixChat\Model\MatrixUserHistory;

class MatrixUserHistoryRepository
{
    public const string TABLE_NAME = "mcc_matrix_usr_history";

    protected ilDBInterface $db;

    public function __construct(?ilDBInterface $db = null)
    {
        global $DIC;
        $this->db = $db ?? $DIC->database();
    }

    public function create(MatrixUserHistory $matrix_user_history): bool
    {
        $matrix_user_history->setCreatedAt(new DateTime());
        $matrix_user_history->setId($this->db->nextId(self::TABLE_NAME));
        return $this->db->manipulateF(
            "INSERT INTO " . self::TABLE_NAME . " (id, user_id, matrix_user_id, created_at) VALUES (%s, %s, %s, %s)",
            [ilDBConstants::T_INTEGER, ilDBConstants::T_INTEGER, ilDBConstants::T_TEXT, ilDBConstants::T_INTEGER],
            [
                    $matrix_user_history->getId(),
                    $matrix_user_history->getUserId(),
                    $matrix_user_history->getMatrixUserId(),
                    $matrix_user_history->getCreatedAt()->getTimestamp()
                ]
        ) === 1;
    }
}
