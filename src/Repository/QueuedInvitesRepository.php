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

use ilDBConstants;
use ilDBInterface;
use ILIAS\Plugin\MatrixChat\Model\UserRoomAddQueue;

class QueuedInvitesRepository
{
    private static ?QueuedInvitesRepository $instance = null;
    protected ilDBInterface $db;

    protected const string TABLE_NAME = "mcc_queued_invites";

    public function __construct(?ilDBInterface $db = null)
    {
        if ($db) {
            $this->db = $db;
        } else {
            global $DIC;
            $this->db = $DIC->database();
        }
    }

    public static function getInstance(?ilDBInterface $db = null): self
    {
        if (self::$instance) {
            return self::$instance;
        }
        return self::$instance = new self($db);
    }

    public function exists(int $user_id, int $ref_id): bool
    {
        $result = $this->db->queryF(
            "SELECT * FROM " . self::TABLE_NAME . " WHERE user_id = %s AND ref_id = %s",
            [ilDBConstants::T_INTEGER, ilDBConstants::T_INTEGER],
            [$user_id, $ref_id]
        );

        return $result->numRows() === 1;
    }

    public function create(UserRoomAddQueue $user_room_add_queue): bool
    {
        if ($this->exists($user_room_add_queue->getUserId(), $user_room_add_queue->getRefId())) {
            return false;
        }

        return $this->db->manipulateF(
            "INSERT INTO " . self::TABLE_NAME . " (user_id, ref_id) VALUES (%s, %s)",
            [ilDBConstants::T_INTEGER, ilDBConstants::T_INTEGER],
            [
                    $user_room_add_queue->getUserId(),
                    $user_room_add_queue->getRefId(),
                ]
        ) === 1;
    }

    public function deleteAll(int $ref_id): void
    {
        $this->db->manipulateF(
            "DELETE FROM " . self::TABLE_NAME . " WHERE ref_id = %s",
            [ilDBConstants::T_INTEGER],
            [$ref_id]
        );
    }

    public function delete(UserRoomAddQueue $user_room_add_queue): bool
    {
        return $this->db->manipulateF(
            "DELETE FROM " . self::TABLE_NAME . " WHERE user_id = %s AND ref_id = %s",
            [ilDBConstants::T_INTEGER, ilDBConstants::T_INTEGER],
            [
                    $user_room_add_queue->getUserId(),
                    $user_room_add_queue->getRefId(),
                ]
        ) === 1;
    }

    public function read(int $user_id, int $obj_ref_id): ?UserRoomAddQueue
    {
        $result = $this->db->queryF(
            "SELECT * FROM " . self::TABLE_NAME . " WHERE user_id = %s AND ref_id = %s",
            [ilDBConstants::T_INTEGER, ilDBConstants::T_INTEGER],
            [$user_id, $obj_ref_id]
        );

        $data = $this->db->fetchAssoc($result);

        if (!$data) {
            return null;
        }

        return new UserRoomAddQueue((int) $data["user_id"], (int) $data["ref_id"]);
    }

    /** @return UserRoomAddQueue[] */
    public function readAllByUserId(int $user_id): array
    {
        $result = $this->db->queryF(
            "SELECT * FROM " . self::TABLE_NAME . " WHERE user_id = %s",
            [ilDBConstants::T_INTEGER],
            [$user_id]
        );

        $data = [];
        while ($row = $this->db->fetchAssoc($result)) {
            $data[] = new UserRoomAddQueue((int) $row["user_id"], (int) $row["ref_id"]);
        }
        return $data;
    }

    /** @return array<int, list<UserRoomAddQueue> */
    public function readAllGroupedByRefId(): array
    {
        $result = $this->db->query(
            "SELECT * FROM " . self::TABLE_NAME
        );

        $data = [];
        while ($row = $this->db->fetchAssoc($result)) {
            $ref_id = (int) $row["ref_id"];
            if (!array_key_exists($ref_id, $data)) {
                $data[$ref_id] = [];
            }

            $data[$ref_id][] = new UserRoomAddQueue((int) $row["user_id"], $ref_id);
        }
        return $data;
    }

    /** @return UserRoomAddQueue[] */
    public function readAllByRefId(int $ref_id): array
    {
        $result = $this->db->queryF(
            "SELECT * FROM " . self::TABLE_NAME . " WHERE ref_id = %s",
            [ilDBConstants::T_INTEGER],
            [$ref_id]
        );

        $data = [];
        while ($row = $this->db->fetchAssoc($result)) {
            $data[] = new UserRoomAddQueue((int) $row["user_id"], (int) $row["ref_id"]);
        }
        return $data;
    }
}
