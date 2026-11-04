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

namespace ILIAS\Plugin\MatrixChat\Job;

use ILIAS\Cron\CronJob;
use ILIAS\Cron\Job\JobResult;
use ILIAS\Cron\Job\Schedule\JobScheduleType;
use ILIAS\DI\Container;
use ILIAS\Plugin\MatrixChat\Controller\ChatController;
use ILIAS\Plugin\MatrixChat\Model\UserConfig;
use ILIAS\Plugin\MatrixChat\Model\UserRoomAddQueue;
use ILIAS\Plugin\MatrixChat\Repository\CourseSettingsRepository;
use ILIAS\Plugin\MatrixChat\Repository\QueuedInvitesRepository;
use ilLogger;
use ilMatrixChatPlugin;
use ilObject;
use ilObjUser;
use ilParticipants;
use ReflectionClass;
use Throwable;

class ProcessQueuedInvitesJob extends CronJob
{
    private readonly Container $dic;
    private readonly ilLogger $logger;
    private readonly QueuedInvitesRepository $queued_invites_repo;
    private readonly CourseSettingsRepository $course_settings_repo;

    public function __construct(Container $dic, private readonly ilMatrixChatPlugin $plugin)
    {
        $this->dic = $dic;
        $this->logger = $this->dic->logger()->root();
        $this->queued_invites_repo = new QueuedInvitesRepository($this->dic->database());
        $this->course_settings_repo = new CourseSettingsRepository($this->dic->database());
    }

    public function getId(): string
    {
        return (new ReflectionClass($this))->getShortName();
    }

    public function getTitle(): string
    {
        return $this->plugin->txt("job.title");
    }

    public function getDescription(): string
    {
        return $this->plugin->txt("job.description");
    }

    public function hasAutoActivation(): bool
    {
        return true;
    }

    public function hasFlexibleSchedule(): bool
    {
        return true;
    }

    public function getDefaultScheduleType(): JobScheduleType
    {
        return JobScheduleType::IN_HOURS;
    }

    public function getDefaultScheduleValue(): ?int
    {
        return 1;
    }

    public function run(): JobResult
    {
        $cron_result = new JobResult();

        $matrix_api = $this->plugin->getMatrixApi();

        $total = 0;
        $skipped = 0;
        $invited = 0;
        $failed = 0;

        /** @var UserRoomAddQueue[] $queued_invites */
        foreach ($this->queued_invites_repo->readAllGroupedByRefId() as $ref_id => $queued_invites) {
            $total += count($queued_invites);

            if (!ilObject::_exists($ref_id, true)) {
                $this->logger->warning("Skipping invite queue check for object with ref-id '$ref_id'. Object does not exist");
                $skipped += count($queued_invites);
                continue;
            }

            if (ilObject::lookupOfflineStatus(ilObject::_lookupObjId($ref_id))) {
                //Don't process queue entries for objects that are offline
                continue;
            }

            $course_settings = $this->course_settings_repo->read($ref_id);
            if (!$course_settings->getMatrixRoomId()) {
                $this->logger->info("Skipping invite queue check for object with ref-id '$ref_id'. Matrix-Room-ID not defined");
                $skipped += count($queued_invites);
                continue;
            }

            $room = $matrix_api->getRoom($course_settings->getMatrixRoomId());
            if (!$room) {
                $this->logger->warning("Unable to process invite queue for object with ref_id '$ref_id'. Matrix-Room-ID defined but room not found.");
                $skipped += count($queued_invites);
                continue;
            }

            $participants = ilParticipants::getInstance($ref_id);
            foreach ($queued_invites as $queued_invite) {
                try {
                    $user = new ilObjUser($queued_invite->getUserId());
                } catch (Throwable) {
                    $this->logger->warning(sprintf(
                        "Unable to process invite of user with id '%s' to course with ref-id '%s'",
                        $queued_invite->getUserId(),
                        $ref_id
                    ));
                    if (!$this->queued_invites_repo->delete($queued_invite)) {
                        $this->logger->warning(sprintf(
                            "Error occurred while trying to remove queued invite of user with id '%s' to course with ref-id '%s'",
                            $queued_invite->getUserId(),
                            $ref_id
                        ));
                    }
                    $skipped++;
                    continue;
                }

                $user_config = (new UserConfig($user))->load();

                if (!$user_config->getMatrixUserId()) {
                    $this->logger->info(sprintf(
                        "Can't continue processing queued invite of user with id '%s' to course with ref-id '%s'. Matrix-User-ID not defined yet.",
                        $user->getId(),
                        $ref_id
                    ));
                    $skipped++;
                    continue;
                }

                $matrix_user = $matrix_api->getUser($user_config->getMatrixUserId());

                if ($room->isMember($matrix_user)) {
                    $this->logger->info(sprintf(
                        "Matrix User '%s' is already a member of the room '%s' created for object with ref-id '%s'. Deleting invite from queue",
                        $matrix_user->getId(),
                        $room->getId(),
                        $ref_id
                    ));

                    if (!$this->queued_invites_repo->delete($queued_invite)) {
                        $this->logger->warning(sprintf(
                            "Error occurred while trying to remove queued invite of user with id '%s' to course with ref-id '%s'",
                            $queued_invite->getUserId(),
                            $ref_id
                        ));
                    }
                    $skipped++;
                    continue;
                }

                $space = null;
                if ($course_settings->getMatrixSpaceId()) {
                    $space = $matrix_api->getSpace($course_settings->getMatrixSpaceId());
                }

                if (!$space && $course_settings->getMatrixSpaceId()) {
                    $this->logger->error(sprintf(
                        "Unable to process queued invitation (user-id: %s, ref-id: %s). Space configured but not found",
                        $queued_invite->getUserId(),
                        $queued_invite->getRefId()
                    ));
                    continue;
                }

                if ($space && !$space->isMember($matrix_user)) {
                    if ($matrix_api->getStatusOfUserInRoom(
                        $space,
                        $matrix_user->getId()
                    ) === ChatController::USER_STATUS_INVITE) {
                        $this->logger->info(sprintf(
                            "Skipping inviting user '%s' to space '%s'. User already invited",
                            $matrix_user->getId(),
                            $space->getId()
                        ));
                        $skipped++;
                        continue;
                    }

                    //Todo: Can possibly be replaced with this->plugin->inviteParticipant in the future to reduce code size.
                    if ($matrix_api->inviteUserToRoom($matrix_user, $space)) {
                        $this->logger->info(sprintf(
                            "Invited user '%s' to space '%s'",
                            $matrix_user->getId(),
                            $room->getId()
                        ));
                    }
                }

                if ($matrix_api->getStatusOfUserInRoom(
                    $room,
                    $matrix_user->getId()
                ) === ChatController::USER_STATUS_INVITE) {
                    $this->logger->info(sprintf(
                        "Skipping inviting user '%s' to room '%s'. User already invited",
                        $matrix_user->getId(),
                        $room->getId()
                    ));
                    $skipped++;
                    continue;
                }

                //Todo: Can possibly be replaced with this->plugin->inviteParticipant in the future to reduce code size.
                if ($matrix_api->inviteUserToRoom($matrix_user, $room, $this->plugin->determinePowerLevelOfParticipant($participants, $user->getId()))) {
                    $this->logger->info(sprintf(
                        "Invited user '%s' to room '%s' created for object with ref-id '%s'",
                        $matrix_user->getId(),
                        $room->getId(),
                        $ref_id
                    ));
                    $invited++;
                } else {
                    $this->logger->info(sprintf(
                        "Error occurred while trying to invite user '%s' to room '%s' created for object with ref-id '%s'",
                        $matrix_user->getId(),
                        $room->getId(),
                        $ref_id
                    ));
                    $failed++;
                }
            }
        }

        $cron_result->setStatus(JobResult::STATUS_OK);
        $cron_result->setMessage(sprintf(
            $this->plugin->txt("job.result"),
            $total,
            $skipped,
            $invited,
            $failed
        ));
        return $cron_result;
    }
}
