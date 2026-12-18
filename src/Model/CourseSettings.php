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

namespace ILIAS\Plugin\MatrixChat\Model;

class CourseSettings
{
    public function __construct(
        private readonly int $course_id,
        private ?string $matrix_room_id = null,
        private ?string $matrix_space_id = null,
    ) {
    }

    public function getCourseId(): int
    {
        return $this->course_id;
    }

    public function getMatrixRoomId(): ?string
    {
        return $this->matrix_room_id;
    }

    public function setMatrixRoomId(?string $matrix_room_id): self
    {
        $this->matrix_room_id = $matrix_room_id;
        return $this;
    }

    public function getMatrixSpaceId(): ?string
    {
        return $this->matrix_space_id;
    }

    public function setMatrixSpaceId(?string $matrix_space_id): void
    {
        $this->matrix_space_id = $matrix_space_id;
    }
}
