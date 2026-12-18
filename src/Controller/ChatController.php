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

namespace ILIAS\Plugin\MatrixChat\Controller;

use Exception;
use ilAccessHandler;
use ilAuthUtils;
use ilCourseParticipants;
use ILIAS\DI\Container;
use ILIAS\Filesystem\Stream\Streams;
use ILIAS\HTTP\Services;
use ILIAS\HTTP\Wrapper\WrapperFactory;
use ILIAS\Plugin\Libraries\ControllerHandler\BaseController;
use ILIAS\Plugin\Libraries\ControllerHandler\ControllerHandler;
use ILIAS\Plugin\MatrixChat\Api\MatrixApi;
use ILIAS\Plugin\MatrixChat\Enum\RoomCreationLocation;
use ILIAS\Plugin\MatrixChat\Enum\SpaceSelection;
use ILIAS\Plugin\MatrixChat\Form\ChatSettingsForm;
use ILIAS\Plugin\MatrixChat\Form\ConfirmDeleteRoomForm;
use ILIAS\Plugin\MatrixChat\Model\ChatMember;
use ILIAS\Plugin\MatrixChat\Model\CourseSettings;
use ILIAS\Plugin\MatrixChat\Model\MatrixRoom;
use ILIAS\Plugin\MatrixChat\Model\PluginConfig;
use ILIAS\Plugin\MatrixChat\Model\UserConfig;
use ILIAS\Plugin\MatrixChat\Repository\CourseSettingsRepository;
use ILIAS\Plugin\MatrixChat\Repository\QueuedInvitesRepository;
use ILIAS\Plugin\MatrixChat\Table\ChatMemberTable;
use ILIAS\Plugin\MatrixChat\Utils\UiUtil;
use ILIAS\UI\Factory;
use ILIAS\UI\Renderer;
use ilLanguage;
use ilLogger;
use ilMatrixChatPlugin;
use ilMatrixChatUIHookGUI;
use ilObjCourseGUI;
use ilObject;
use ilObjGroupGUI;
use ilObjUser;
use ilParticipants;
use ilRepositoryGUI;
use ilTabsGUI;
use ilUIPluginRouterGUI;
use ReflectionMethod;
use Throwable;

class ChatController extends BaseController
{
    public const string CMD_SHOW_CHAT = "showChat";
    public const string CMD_SHOW_CHAT_SETTINGS = "showChatSettings";
    public const string CMD_CREATE_ROOM = "createRoom";
    public const string CMD_SHOW_CONFIRM_DELETE_ROOM = "showConfirmDeleteRoom";
    public const string CMD_DELETE_ROOM = "deleteRoom";
    public const string CMD_SHOW_CHAT_MEMBERS = "showChatMembers";
    public const string CMD_INVITE_SELECTED_PARTICIPANTS = "inviteSelectedParticipants";
    public const string CMD_INVITE_PARTICIPANT = "inviteParticipant";
    public const string CMD_APPLY_MEMBER_TABLE_FILTER = "applyMemberTableFilter";
    public const string CMD_RESET_MEMBER_TABLE_FILTER = "resetMemberTableFilter";
    public const string AJAX_CMD_AUTOCOMPLETE_SPACE_NAME = "ajaxAutocompleteSpaceName";

    public const string TAB_CHAT = "tab_chat";
    public const string SUB_TAB_CHAT = "sub_tab_chat";
    public const string SUB_TAB_CHAT_SETTINGS = "sub_tab_chat_settings";
    public const string SUB_TAB_MEMBERS = "sub_tab_chat_members";

    public const string USER_STATUS_UNKNOWN = "unknown";
    public const string USER_STATUS_NO_INVITE = "notInvite";
    public const string USER_STATUS_INVITE = "invite";
    public const string USER_STATUS_JOIN = "join";
    public const string USER_STATUS_LEAVE = "leave";
    public const string USER_STATUS_BAN = "ban";
    public const string USER_STATUS_QUEUE = "queue";

    private readonly ilTabsGUI $tabs;
    private readonly ilMatrixChatPlugin $plugin;
    private readonly CourseSettingsRepository $course_settings_repo;
    private readonly CourseSettings $course_settings;
    private readonly int $ref_id;
    private readonly ilAccessHandler $access;
    private readonly MatrixApi $matrix_api;
    private readonly QueuedInvitesRepository $queued_invites_repo;
    private readonly ilLanguage $lng;
    private readonly Renderer $ui_renderer;
    private readonly Factory $ui_factory;
    private readonly \ILIAS\Refinery\Factory $refinery;
    private readonly WrapperFactory $http_wrapper;
    private readonly Services $http;
    private readonly ilLogger $logger;
    private readonly ilObjUser $user;
    private readonly MailTemplatesController $mail_templates_controller;
    private readonly UiUtil $ui_util;

    public function __construct(Container $dic, ControllerHandler $controller_handler)
    {
        parent::__construct($dic, $controller_handler);
        $this->tabs = $this->dic->tabs();
        $this->plugin = ilMatrixChatPlugin::getInstance();
        $this->ref_id = (int) $this->controller_handler->verifyQueryParameterExists("ref_id");
        $this->access = $this->dic->access();
        $this->matrix_api = $this->plugin->getMatrixApi();
        $this->lng = $this->dic->language();
        $this->ui_renderer = $this->dic->ui()->renderer();
        $this->ui_factory = $this->dic->ui()->factory();
        $this->http_wrapper = $this->dic->http()->wrapper();
        $this->refinery = $this->dic->refinery();
        $this->http = $this->dic->http();
        $this->logger = $this->dic->logger()->root();
        $this->user = $this->dic->user();
        $this->ui_util = new UiUtil($this->dic);

        $this->course_settings_repo = new CourseSettingsRepository($dic->database());
        $this->course_settings = $this->course_settings_repo->read($this->ref_id);
        $this->queued_invites_repo = new QueuedInvitesRepository($dic->database());

        $this->mail_templates_controller = MailTemplatesController::getInstance($this->controller_handler);
    }

    public function showChat(): void
    {
        $this->checkPermissionOnObject("read");
        $this->checkChatActivatedForObject();

        $this->injectTabs(self::TAB_CHAT, self::SUB_TAB_CHAT);

        $user_config = (new UserConfig($this->user))->load();

        $room = null;
        $matrix_room_id = $this->course_settings->getMatrixRoomId();
        if ($matrix_room_id) {
            $room = $this->matrix_api->getRoom($matrix_room_id);
        }

        if (!$matrix_room_id && $this->checkPermissionOnObject("write", false)) {
            $this->ui_util->sendInfo(sprintf(
                $this->plugin->txt("matrix.room.notYetConfigured"),
                $this->lng->txt(ilObject::_lookupType($this->ref_id)),
                $this->getCommandLink(self::CMD_SHOW_CHAT_SETTINGS, [
                    "ref_id" => $this->course_settings->getCourseId()
                ]),
                $this->plugin->txt("matrix.chat.settings")
            ));
        }

        $local_user_config_controller = LocalUserConfigController::getInstance($this->controller_handler);
        $external_user_config_controller = ExternalUserConfigController::getInstance($this->controller_handler);

        $this->ctrl->clearParameterByClass(ilMatrixChatUIHookGUI::class, "ref_id");
        $this->ctrl->clearParameterByClass(ilUIPluginRouterGUI::class, "ref_id");

        $to_chat_settings_button_link = (int) $this->user->getAuthMode(true) === ilAuthUtils::AUTH_LOCAL
            ? $local_user_config_controller->getCommandLink(BaseUserConfigController::CMD_SHOW_USER_CHAT_CONFIG)
            : $external_user_config_controller->getCommandLink(BaseUserConfigController::CMD_SHOW_USER_CHAT_CONFIG);

        if ($user_config->getMatrixUserId()) {
            $matrix_user = $this->matrix_api->getUser($user_config->getMatrixUserId());
            if (!$matrix_user->isExists()) {
                $this->ui_util->sendInfo($this->plugin->txt("matrix.user.account.unknown"));
            } elseif ($room) {
                if ($room->isMember($matrix_user)) {
                    $this->ui_util->sendInfo(sprintf(
                        $this->plugin->txt("matrix.user.account.joined"),
                        $matrix_user->getId()
                    ));
                } else {
                    $this->ui_util->sendInfo(sprintf(
                        $this->plugin->txt("matrix.user.account.invited"),
                        $matrix_user->getId()
                    ));
                }
            }
            $to_chat_settings_button = $this->ui_factory->button()->standard(
                $this->plugin->txt("matrix.user.account.changeMatrixAccountSettings"),
                $to_chat_settings_button_link
            );
        } else {
            $this->ui_util->sendInfo($this->plugin->txt("matrix.user.account.unconfigured"));
            $to_chat_settings_button = $this->ui_factory->button()->standard(
                $this->plugin->txt("matrix.user.account.setupMatrixAccount"),
                $to_chat_settings_button_link
            );
        }

        $this->renderToMainTemplate($this->ui_renderer->render($to_chat_settings_button) . "<br><br>" . $this->plugin->getPluginConfig()->getPageDesignerText());
    }

    public function applyMemberTableFilter(): void
    {
        $table = new ChatMemberTable($this->ref_id, $this);
        $table->writeFilterToSession();
        $table->resetOffset();
        $this->showChatMembers();
    }

    public function resetMemberTableFilter(): void
    {
        $table = new ChatMemberTable($this->ref_id, $this);
        $table->resetOffset();
        $table->resetFilter();
        $this->showChatMembers();
    }

    public function showChatSettings(?ChatSettingsForm $form = null): void
    {
        $this->checkPermissionOnObject("write");
        $this->checkChatActivatedForObject();

        $this->injectTabs(self::TAB_CHAT, self::SUB_TAB_CHAT_SETTINGS);

        $matrix_room_id = $this->course_settings->getMatrixRoomId();

        if (!$form) {
            $form = new ChatSettingsForm(
                $this,
                $this->ref_id,
                $matrix_room_id,
                $this->plugin->getPluginConfig()->getMatrixSpaceName(),
                $this->course_settings->getMatrixSpaceId()
            );

            $form->setValuesByArray([
                "roomCreationLocation" => $this->plugin->getPluginConfig()->getRoomCreationLocation()->value,
                "spaceSelection" => SpaceSelection::GENERAL->value
            ], true);
        }

        $this->renderToMainTemplate($form->getHTML());
    }

    public function showChatMembers(): void
    {
        $this->checkPermissionOnObject("write");
        $this->checkChatActivatedForObject();

        $this->injectTabs(self::TAB_CHAT, self::SUB_TAB_MEMBERS);

        $table = new ChatMemberTable($this->ref_id, $this);

        $room = null;
        if ($this->course_settings->getMatrixRoomId()) {
            $room = $this->matrix_api->getRoom($this->course_settings->getMatrixRoomId());
        }

        if (!$room) {
            $this->ui_util->sendFailure($this->plugin->txt("matrix.chat.room.notFound"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_SETTINGS, ["ref_id" => $this->ref_id]);
        }

        $table->setData($table->buildTableData($this->getChatMembers($room)));

        $this->renderToMainTemplate($table->getHTML());
    }

    public function inviteSelectedParticipants(): void
    {
        $this->checkPermissionOnObject("write");
        $this->checkChatActivatedForObject();

        if (ilObject::lookupOfflineStatus(ilObject::_lookupObjId($this->ref_id))) {
            $this->ui_util->sendFailure($this->plugin->txt("matrix.chat.invite.notPossible.objectOffline"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
        }

        $user_ids = $this->http_wrapper->post()->retrieve(
            "user_id",
            $this->refinery->byTrying([
                $this->refinery->kindlyTo()->listOf($this->refinery->kindlyTo()->int()),
                $this->refinery->always([])
            ])
        );

        if ($user_ids === []) {
            $this->ui_util->sendSuccess($this->plugin->txt("matrix.user.account.invite.multiple.success"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
        }

        $space = null;
        $room = null;

        if ($this->course_settings->getMatrixSpaceId()) {
            $space = $this->matrix_api->getSpace($this->course_settings->getMatrixSpaceId());
            if (!$space) {
                $this->ui_util->sendFailure($this->plugin->txt("matrix.user.account.invite.multiple.failure"));
                $this->ui_util->sendInfo($this->plugin->txt("config.space.status.disconnected"));
                $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
            }
        }

        if ($this->course_settings->getMatrixRoomId()) {
            $room = $this->matrix_api->getRoom($this->course_settings->getMatrixRoomId());
        } else {
            $this->ui_util->sendFailure($this->plugin->txt("matrix.user.account.invite.multiple.failure"));
            $this->ui_util->sendInfo($this->plugin->txt("config.room.status.disconnected"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
        }

        if (!$room) {
            $this->ui_util->sendFailure($this->plugin->txt("matrix.user.account.invite.multiple.failure"));
            $this->ui_util->sendInfo($this->plugin->txt("config.room.status.faulty"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
        }

        $participants = ilParticipants::getInstance($this->ref_id);

        $mail_errors = [];
        $invite_failed = false;
        foreach ($user_ids as $user_id) {
            if (!ilParticipants::_isParticipant($this->ref_id, $user_id)) {
                $this->logger->warning("Unable to invite user with id '$user_id' to room '{$room->getId()}'. User is not a member of the Course/Group with id '$this->ref_id'");
                continue;
            }
            try {
                $user = new ilObjUser($user_id);
            } catch (Throwable) {
                $invite_failed = true;
                $this->logger->warning("Unable to invite user with id '$user_id', No User seems to exist with that id");
                continue;
            }

            $user_config = (new UserConfig($user))->load();

            $matrix_user = null;

            $matrix_user_id = $user_config->getMatrixUserId();
            if ($matrix_user_id) {
                $matrix_user = $this->matrix_api->getUser($matrix_user_id);
            }

            $this->plugin->inviteParticipant(
                $user,
                $this->ref_id,
                $matrix_user,
                $room,
                $space,
                $this->plugin->determinePowerLevelOfParticipant($participants, $user->getId()),
                false
            );

            $mail_error = $this->mail_templates_controller->sendMail(
                $this->ref_id,
                $user,
                $matrix_user
                    ? MailTemplatesController::TEMPLATE_MATRIX_ACCOUNT
                    : MailTemplatesController::TEMPLATE_NO_MATRIX_ACCOUNT,
                $user->getLanguage()
            );
            if ($mail_error) {
                $mail_errors[] = $mail_error;
            }
        }

        if ($invite_failed) {
            $this->ui_util->sendFailure($this->plugin->txt("matrix.user.account.invite.multiple.failure"));
        } else {
            $this->ui_util->sendSuccess($this->plugin->txt("matrix.user.account.invite.multiple.success"));
        }

        $this->mail_templates_controller->showMailErrors($mail_errors);

        $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
    }

    public function inviteParticipant(): void
    {
        $this->checkPermissionOnObject("write");
        $this->checkChatActivatedForObject();

        $user_id = $this->http_wrapper->query()->retrieve(
            "user_id",
            $this->refinery->byTrying([
                $this->refinery->kindlyTo()->int(),
                $this->refinery->always(null)
            ])
        );

        if (!$user_id) {
            $this->ui_util->sendFailure(sprintf(
                $this->plugin->txt("general.plugin.requiredParameterMissing"),
                "user_id"
            ));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
        }

        if (!ilParticipants::_isParticipant($this->ref_id, $user_id)) {
            $this->ui_util->sendFailure($this->plugin->txt("matrix.user.account.invite.failed.userNotMember"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
        }

        if (ilObject::lookupOfflineStatus(ilObject::_lookupObjId($this->ref_id))) {
            $this->ui_util->sendFailure($this->plugin->txt("matrix.chat.invite.notPossible.objectOffline"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
        }

        $space = null;
        $room = null;

        if ($this->course_settings->getMatrixSpaceId()) {
            $space = $this->matrix_api->getSpace($this->course_settings->getMatrixSpaceId());
            if (!$space) {
                $this->ui_util->sendFailure($this->plugin->txt("config.space.status.faulty"));
                $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
            }
        }

        if ($this->course_settings->getMatrixRoomId()) {
            $room = $this->matrix_api->getRoom($this->course_settings->getMatrixRoomId());
        } else {
            $this->ui_util->sendFailure($this->plugin->txt("config.room.status.disconnected"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
        }

        if (!$room) {
            $this->ui_util->sendFailure($this->plugin->txt("config.room.status.faulty"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
        }

        try {
            $user = new ilObjUser($user_id);
        } catch (Throwable) {
            $this->ui_util->sendFailure($this->plugin->txt("matrix.user.account.invite.failed"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
            return;
        }

        $user_config = (new UserConfig($user))->load();

        $matrix_user = null;
        if ($user_config->getMatrixUserId()) {
            $matrix_user = $this->matrix_api->getUser($user_config->getMatrixUserId());
        }

        if (!$matrix_user) {
            $this->logger->info("Unable to invite user to room '{$room->getId()}'. User to be invited has not configured a matrix user yet.");
            $this->ui_util->sendFailure($this->plugin->txt("matrix.user.account.invite.failed"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
        }

        $participants = ilParticipants::getInstance($this->ref_id);

        $invited = $this->plugin->inviteParticipant(
            $user,
            $this->ref_id,
            $matrix_user,
            $room,
            $space,
            $this->plugin->determinePowerLevelOfParticipant($participants, $user->getId()),
            false
        );

        if (!$invited) {
            $this->ui_util->sendFailure($this->plugin->txt("matrix.user.account.invite.failed"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
        }

        $mail_error = $this->mail_templates_controller->sendMail(
            $this->ref_id,
            $user,
            $matrix_user
                ? MailTemplatesController::TEMPLATE_MATRIX_ACCOUNT
                : MailTemplatesController::TEMPLATE_NO_MATRIX_ACCOUNT,
            $user->getLanguage()
        );
        $this->mail_templates_controller->showMailErrors($mail_error ? [$mail_error] : []);

        $this->ui_util->sendSuccess($this->plugin->txt("matrix.user.account.invite.success"));
        $this->redirectToCommand(self::CMD_SHOW_CHAT_MEMBERS, ["ref_id" => $this->ref_id]);
    }

    /** @return ChatMember[] */
    protected function getChatMembers(MatrixRoom $room): array
    {
        $chat_members = [];
        $participants = ilParticipants::getInstance($this->course_settings->getCourseId());
        $is_crs = $participants instanceof ilCourseParticipants;
        foreach ($participants->getParticipants() as $participant_id) {
            $participant_id = (int) $participant_id;
            $user = new ilObjUser($participant_id);
            $user_config = (new UserConfig($user))->load();

            $role_text = $this->lng->txt($is_crs ? "il_crs_member" : "il_grp_member");
            if ($participants->isTutor($participant_id)) {
                $role_text = $this->lng->txt("il_crs_tutor");
            }
            if ($participants->isAdmin($participant_id)) {
                $role_text = $this->lng->txt($is_crs ? "il_crs_admin" : "il_grp_admin");
            }

            if ($room->isMember($user_config->getMatrixUserId())) {
                $status = self::USER_STATUS_JOIN;
            } else {
                $status = $this->matrix_api->getStatusOfUserInRoom(
                    $room,
                    $user_config->getMatrixUserId()
                );
            }

            if (in_array(
                $status,
                [
                    self::USER_STATUS_NO_INVITE,
                    self::USER_STATUS_LEAVE,
                ],
                true
            )
            ) {
                $user_room_add_queue = $this->queued_invites_repo->read($user->getId(), $this->ref_id);
                if ($user_room_add_queue) {
                    $status = self::USER_STATUS_QUEUE;
                }
            }

            $chat_members[] = new ChatMember(
                $user->getId(),
                $user->getFullname(),
                $user->getLogin(),
                $role_text,
                $status,
                $user_config->getMatrixUserId()
            );
        }
        return $chat_members;
    }

    public function createRoom(): void
    {
        $this->checkPermissionOnObject("write");
        $this->checkChatActivatedForObject();

        $plugin_config = $this->plugin->getPluginConfig();
        $course_settings = $this->course_settings;
        $form = new ChatSettingsForm($this, $this->ref_id);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            $this->showChatSettings($form);
            return;
        }

        $form->setValuesByPost();

        $is_independent = false;
        $matrix_space_id = $this->determineMatrixSpaceId($form, $plugin_config, $is_independent);

        $matrix_room_id = $course_settings->getMatrixRoomId();
        $room = null;
        $space = null;

        if ($matrix_room_id) {
            $room = $this->matrix_api->getRoom($matrix_room_id);
        }

        if ($matrix_space_id) {
            $space = $this->matrix_api->getSpace($matrix_space_id);
        }

        if (!$space && !$is_independent) {
            $this->ui_util->sendFailure($this->plugin->txt("matrix.space.notFound"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_SETTINGS, ["ref_id" => $this->ref_id]);
        }

        if (!$room) {
            $matrix_room_name = $this->buildRoomPrefix($course_settings->getCourseId());
            $room = $this->matrix_api->createRoom(
                $matrix_room_name,
                $this->plugin->getPluginConfig()->isEnableRoomEncryption(),
                $space
            );
            if (!$room) {
                $this->ui_util->sendFailure(sprintf($this->plugin->txt("matrix.room.creation.failure"), $matrix_room_name));
                $this->redirectToCommand(self::CMD_SHOW_CHAT_SETTINGS, ["ref_id" => $this->ref_id]);
            }
        }

        $course_settings->setMatrixRoomId($room->getId());
        $course_settings->setMatrixSpaceId($matrix_space_id);
        try {
            $this->course_settings_repo->save($course_settings);
        } catch (Exception) {
            $this->ui_util->sendFailure($this->plugin->txt("general.update.failed"));
            $this->redirectToCommand(self::CMD_SHOW_CHAT_SETTINGS, ["ref_id" => $this->ref_id]);
        }

        $participants = ilParticipants::getInstance($course_settings->getCourseId());
        $object_offline = ilObject::lookupOfflineStatus(ilObject::_lookupObjId($course_settings->getCourseId()));
        $mail_errors = [];
        foreach ($participants->getParticipants() as $participant_id) {
            $user = new ilObjUser($participant_id);
            $user_config = (new UserConfig($user))->load();

            $matrix_user_id = $user_config->getMatrixUserId();
            if ($matrix_user_id) {
                $matrix_user = $this->matrix_api->getUser($matrix_user_id);
            } else {
                $matrix_user = null;
            }

            $this->plugin->inviteParticipant(
                $user,
                $course_settings->getCourseId(),
                $matrix_user,
                $room,
                $space,
                $this->plugin->determinePowerLevelOfParticipant($participants, $user->getId()),
                $object_offline
            );

            $mail_error = $this->mail_templates_controller->sendMail(
                $this->ref_id,
                $user,
                $matrix_user
                    ? MailTemplatesController::TEMPLATE_MATRIX_ACCOUNT
                    : MailTemplatesController::TEMPLATE_NO_MATRIX_ACCOUNT,
                $user->getLanguage()
            );
            if ($mail_error) {
                $mail_errors[] = $mail_error;
            }
        }

        $this->ui_util->sendSuccess($this->plugin->txt("general.update.success"));

        $this->mail_templates_controller->showMailErrors($mail_errors);

        $this->redirectToCommand(self::CMD_SHOW_CHAT_SETTINGS, ["ref_id" => $this->ref_id]);
    }

    protected function buildRoomPrefix(int $obj_ref_id): string
    {
        $obj_title = ilObject::_lookupTitle(ilObject::_lookupObjId($obj_ref_id));
        $room_prefix = $this->plugin->getPluginConfig()->getRoomPrefix();

        foreach ($this->plugin->getRoomSchemeVariables() as $key => $value) {
            $room_prefix = str_replace("{" . $key . "}", $value, $room_prefix);
        }
        return $room_prefix . $obj_title;
    }

    public function showConfirmDeleteRoom(?ConfirmDeleteRoomForm $form = null): void
    {
        $this->checkPermissionOnObject("write");
        $this->checkChatActivatedForObject();

        if (!$form) {
            $form = new ConfirmDeleteRoomForm($this, $this->ref_id);
        }
        $this->main_tpl->setContent($form->getHTML());
        $this->main_tpl->printToStdOut();
    }

    public function deleteRoom(): void
    {
        $this->checkPermissionOnObject("write");
        $this->checkChatActivatedForObject();

        $form = new ConfirmDeleteRoomForm($this, $this->ref_id);
        if (!$form->checkInput()) {
            $form->setValuesByPost();
            $this->showConfirmDeleteRoom($form);
            return;
        }

        $form->setValuesByPost();

        $purge = (bool) $form->getInput("purge");
        $block = (bool) $form->getInput("block");

        $room = $this->matrix_api->getRoom($this->course_settings->getMatrixRoomId());

        $this->queued_invites_repo->deleteAll($this->course_settings->getCourseId());

        if (!$room) {
            $this->course_settings->setMatrixRoomId(null);
            $this->course_settings->setMatrixSpaceId(null);
            if ($this->course_settings_repo->save($this->course_settings)) {
                $this->ui_util->sendSuccess(
                    $this->plugin->txt("matrix.chat.room.delete.success")
                );
                $this->redirectToCommand(
                    self::CMD_SHOW_CHAT_SETTINGS,
                    ["ref_id" => $this->ref_id]
                );
            }
        }

        if ($room) {
            $delete_success = $this->matrix_api->deleteRoom($room, "", $purge, $block);
            if ($delete_success) {
                $this->course_settings->setMatrixRoomId(null);
                $this->course_settings->setMatrixSpaceId(null);
            }

            if ($this->course_settings_repo->save($this->course_settings)) {
                if ($delete_success) {
                    $this->ui_util->sendSuccess($this->plugin->txt("matrix.chat.room.delete.success"));
                } else {
                    $this->ui_util->sendFailure($this->plugin->txt("matrix.chat.room.delete.failed"));
                }
                $this->redirectToCommand(
                    self::CMD_SHOW_CHAT_SETTINGS,
                    ["ref_id" => $this->ref_id]
                );
            }
        }

        $this->ui_util->sendFailure($this->plugin->txt("matrix.chat.room.delete.failed"));
        $this->redirectToCommand(self::CMD_SHOW_CHAT_SETTINGS, ["ref_id" => $this->ref_id]);
    }

    public function checkChatActivatedForObject(bool $redirect_to_info_screen_on_fail = true): bool
    {
        $activated = in_array(
            ilObject::_lookupType($this->ref_id, true),
            $this->plugin->getPluginConfig()->getSupportedObjectTypes(),
            true
        );

        if (!$activated && $redirect_to_info_screen_on_fail) {
            $this->ui_util->sendFailure($this->lng->txt("permission_denied"));
            $this->redirectToInfoTab();
        }

        return $activated;
    }

    public function checkPermissionOnObject(string $permission, bool $redirect_to_info_screen_on_fail = true): bool
    {
        $has_access = $this->access->checkAccess($permission, "", $this->ref_id);
        if (!$has_access && $redirect_to_info_screen_on_fail) {
            $this->ui_util->sendFailure($this->lng->txt("permission_denied"));
            $this->redirectToInfoTab();
        }

        return $has_access;
    }

    public function ajaxAutocompleteSpaceName(): never
    {
        $term = $this->http_wrapper->query()->retrieve(
            "term",
            $this->refinery->byTrying([
                $this->refinery->kindlyTo()->string(),
                 $this->refinery->always("")
            ])
        );

        $autocomplete_items = [];

        if ($term && $this->checkPermissionOnObject("write", false)) {
            foreach ($this->matrix_api->getRooms($term, false, "m.space") as $room) {
                if ($room->getId() === $this->plugin->getPluginConfig()->getMatrixSpaceId()) {
                    continue;
                }
                $autocomplete_items[] = [
                    "value" => $room->getId(),
                    "label" => $room->getName() . " ({$room->getId()})"
                ];
            }
        }

        $this->http->saveResponse(
            $this->http->response()->withBody(
                Streams::ofString(
                    json_encode([
                        "items" => $autocomplete_items,
                        "hasMoreResults" => false
                    ], JSON_THROW_ON_ERROR)
                )
            )
        );
        $this->http->sendResponse();
        $this->http->close();
    }

    public function redirectToInfoTab(): void
    {
        $this->ctrl->setParameterByClass(ilRepositoryGUI::class, "ref_id", $this->ref_id);
        $this->ctrl->redirectByClass(ilRepositoryGUI::class, "view");
    }

    protected function injectTabs(string $active_tab = null, string $active_sub_tab = null): void
    {
        $this->ctrl->setParameterByClass(ilUIPluginRouterGUI::class, "ref_id", $this->course_settings->getCourseId());
        $gui = null;
        switch (ilObject::_lookupType($this->course_settings->getCourseId(), true)) {
            case "crs":
                $gui = new ilObjCourseGUI([], $this->course_settings->getCourseId(), true);
                break;
            case "grp":
                $gui = new ilObjGroupGUI([], $this->course_settings->getCourseId(), true);
                break;
        }

        if ($gui) {
            $reflection_method = new ReflectionMethod($gui, "setTitleAndDescription");
            $reflection_method->invoke($gui);
        }

        if ($this->checkChatActivatedForObject()) {
            $this->tabs->clearSubTabs();

            $this->tabs->setBackTarget(
                $this->lng->txt("back"),
                $this->ctrl->getLinkTargetByClass([ilRepositoryGUI::class, $gui::class], 'edit')
            );

            $this->tabs->addTab(
                self::TAB_CHAT,
                $this->plugin->txt("chat"),
                $this->getCommandLink(self::CMD_SHOW_CHAT, [
                    "ref_id" => $this->ref_id
                ])
            );
            $this->tabs->addSubTab(
                self::SUB_TAB_CHAT,
                $this->plugin->txt("chat"),
                $this->getCommandLink(self::CMD_SHOW_CHAT, [
                    "ref_id" => $this->ref_id
                ])
            );

            if ($this->checkPermissionOnObject("write", false)) {

                if ($this->course_settings->getMatrixRoomId()) {
                    $this->tabs->addSubTab(
                        self::SUB_TAB_MEMBERS,
                        $this->plugin->txt("matrix.chat.members"),
                        $this->getCommandLink(self::CMD_SHOW_CHAT_MEMBERS, [
                            "ref_id" => $this->course_settings->getCourseId()
                        ])
                    );
                }

                $this->tabs->addSubTab(
                    self::SUB_TAB_CHAT_SETTINGS,
                    $this->plugin->txt("matrix.chat.settings"),
                    $this->getCommandLink(self::CMD_SHOW_CHAT_SETTINGS, [
                        "ref_id" => $this->course_settings->getCourseId()
                    ])
                );
            }

            $this->tabs->setForcePresentationOfSingleTab(true);
        }

        if ($active_tab) {
            $this->tabs->activateTab($active_tab);
        }

        if ($active_sub_tab) {
            $this->tabs->activateSubTab($active_sub_tab);
        }
    }

    public function getCtrlClassesForCommand(string $cmd): array
    {
        return [ilUIPluginRouterGUI::class, ilMatrixChatUIHookGUI::class];
    }

    private function determineMatrixSpaceId(ChatSettingsForm $form, PluginConfig $plugin_config, bool &$is_independent): ?string
    {
        $room_creation_location = RoomCreationLocation::from($form->getInput("roomCreationLocation"));

        switch ($room_creation_location) {
            case RoomCreationLocation::INDEPENDENT:
                $is_independent = true;
                return null;
            case RoomCreationLocation::SPACE:
                $space_selection = SpaceSelection::from($form->getInput("spaceSelection"));

                switch ($space_selection) {
                    case SpaceSelection::GENERAL:
                        return $plugin_config->getMatrixSpaceId();
                    case SpaceSelection::CUSTOM:
                        $title = $form->getInput("customSpaceTitle");

                        if (
                            str_starts_with($title, "!")
                            && str_ends_with($title, ":" . $plugin_config->getMatrixServerName())
                        ) {
                            return $title;
                        }

                        $matrix_space = $this->matrix_api->createSpace($title);
                        if (!$matrix_space) {
                            $this->ui_util->sendFailure(sprintf($this->plugin->txt("matrix.room.creation.failure"), $title));
                            $this->redirectToCommand(self::CMD_SHOW_CHAT_SETTINGS, ["ref_id" => $this->ref_id]);
                            return null;
                        }
                        return $matrix_space->getId();
                }

                break;
        }
        return null;
    }
}
