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

namespace ILIAS\Plugin\MatrixChat\Table;

use Exception;
use ilCtrlInterface;
use ILIAS\DI\Container;
use ILIAS\Plugin\MatrixChat\Enum\PluginAsset;
use ILIAS\Plugin\MatrixChat\Controller\ChatController;
use ILIAS\Plugin\MatrixChat\Model\ChatMember;
use ILIAS\UI\Factory;
use ILIAS\UI\Renderer;
use ilLegacyFormElementsUtil;
use ilMatrixChatPlugin;
use ilMatrixChatUIHookGUI;
use ilObject;
use ilObjRole;
use ilRbacReview;
use ilSelectInputGUI;
use ilTable2GUI;
use ilTextInputGUI;

class ChatMemberTable extends ilTable2GUI
{
    public const string ID = "ChatMemberTable";

    private readonly ilMatrixChatPlugin $plugin;
    private readonly Container $dic;
    private readonly ilRbacReview $rbac_review;
    private readonly Renderer $ui_renderer;
    private readonly Factory $ui_factory;

    public function __construct(private readonly int $ref_id, private readonly ChatController $controller)
    {
        global $DIC;
        $this->dic = $DIC;
        $this->plugin = ilMatrixChatPlugin::getInstance();
        $this->rbac_review = $this->dic->rbac()->review();
        $this->ui_renderer = $this->dic->ui()->renderer();
        $this->ui_factory = $this->dic->ui()->factory();

        $this->setId(self::ID);
        $this->setTitle($this->plugin->txt("matrix.chat.members"));

        parent::__construct(new ilMatrixChatUIHookGUI());

        $this->setExternalSorting(false);
        $this->setExternalSegmentation(false);

        $this->setDefaultOrderField("name");
        $this->setDefaultOrderDirection("desc");
        $this->setEnableHeader(true);

        $this->setFormAction($this->controller->getCommandLink(
            ChatController::CMD_SHOW_CHAT_MEMBERS,
            ["ref_id" => $this->ref_id],
            true
        ));
        $this->setRowTemplate($this->plugin->assetsFile(PluginAsset::TEMPLATES, "table/tpl.chatMemberTable_row.html", false));

        $this->addColumn("", "", "1%", true);
        $this->addColumns([
            $this->lng->txt("name") => "name",
            $this->lng->txt("username") => "username",
            $this->lng->txt("role") => "role",
            $this->plugin->txt("matrix.chat.status") => "status",
            $this->plugin->txt("matrix.user.account") => "matrix_user_id",
            $this->plugin->txt("matrix.chat.invite") => "",
        ]);

        $this->setSelectAllCheckbox("user_id");
        if (!ilObject::lookupOfflineStatus(ilObject::_lookupObjId($this->ref_id))) {
            $this->addMultiCommand(
                ChatController::getCommand(ChatController::CMD_INVITE_SELECTED_PARTICIPANTS),
                $this->plugin->txt("matrix.chat.invite")
            );
        }

        $this->setSelectAllCheckbox("user_id");
        $this->initFilter();
    }

    private function addColumns(array $columns): void
    {
        foreach ($columns as $text => $sort_field) {
            $this->addColumn($text, $sort_field);
        }
    }

    /**
     * @param ChatMember[] $chat_members
     */
    public function buildTableData(array $chat_members): array
    {
        $table_data = [];

        $object_offline = ilObject::lookupOfflineStatus(ilObject::_lookupObjId($this->ref_id));
        foreach ($this->filterData($chat_members) as $chat_member) {
            $invite_button = null;
            if (in_array(
                $chat_member->getStatus(),
                [
                        ChatController::USER_STATUS_LEAVE,
                        ChatController::USER_STATUS_NO_INVITE,
                    ],
                true
            ) || ($chat_member->getStatus() === ChatController::USER_STATUS_QUEUE && $chat_member->getMatrixUserId())) {
                $invite_button = $this->ui_factory->button()->standard(
                    $this->plugin->txt("matrix.chat.invite"),
                    $this->controller->getCommandLink(ChatController::CMD_INVITE_PARTICIPANT, [
                        "ref_id" => $this->ref_id,
                        "user_id" => $chat_member->getUserId()
                    ]) . "&" . ilCtrlInterface::CMD_MODE_ASYNC
                );
            }

            $status_icon = match ($chat_member->getStatus()) {
                ChatController::USER_STATUS_JOIN => $this->ui_factory->symbol()->glyph()->apply(),
                ChatController::USER_STATUS_INVITE, ChatController::USER_STATUS_QUEUE => $this->ui_factory->symbol()->glyph()->time(),
                ChatController::USER_STATUS_LEAVE, ChatController::USER_STATUS_BAN => $this->ui_factory->symbol()->glyph()->close(),
                default => $this->ui_factory->symbol()->glyph()->help(),
            };

            $invite_text = "";
            if ($invite_button && $chat_member->getMatrixUserId()) {
                $invite_text = "<span class='inviteButton-wrapper'>{$this->ui_renderer->render($invite_button)}</span>";
            } elseif (!$chat_member->getMatrixUserId()) {
                $invite_text = $this->plugin->txt("matrix.chat.invite.notPossible");
            }

            if ($object_offline) {
                $invite_text = $this->plugin->txt("matrix.chat.invite.notPossible.objectOffline");
            }

            $table_data[] = [
                "checkbox" => ilLegacyFormElementsUtil::formCheckbox(
                    false,
                    "user_id[]",
                    (string) $chat_member->getUserId()
                ),
                "name" => $chat_member->getName(),
                "username" => $chat_member->getLogin(),
                "role" => $chat_member->getRoleText(),
                "status" => $this->ui_renderer->render($status_icon) . " " . $this->plugin->txt("matrix.user.status.{$chat_member->getStatus()}"),
                "matrix_user_id" => $chat_member->getMatrixUserId(),
                "invite" => $invite_text
            ];
        }
        return $table_data;
    }

    /**
     * @param ChatMember[] $chat_members
     * @return ChatMember[]
     */
    private function filterData(array $chat_members): array
    {
        $name_filter = $this->getFilterValue($this->getFilterItemByPostVar("name"));
        $role_filter = $this->getFilterValue($this->getFilterItemByPostVar("role"));

        $filtered_chat_members = [];
        foreach ($chat_members as $chat_member) {
            if ($name_filter === "" || str_contains($chat_member->getName(), $name_filter)) {
                $name_match = true;
            } else {
                $name_match = false;
            }

            if ($role_filter === "" || str_contains($chat_member->getRoleText(), $role_filter)) {
                $role_match = true;
            } else {
                $role_match = false;
            }

            if ($name_match && $role_match) {
                $filtered_chat_members[] = $chat_member;
            }
        }

        return $filtered_chat_members;
    }

    /**
     * @throws Exception
     */
    public function initFilter(): void
    {
        $name = new ilTextInputGUI($this->lng->txt("name"), "name");

        $role_options = [
            "" => $this->lng->txt("all_roles")
        ];
        foreach ($this->rbac_review->getLocalRoles($this->ref_id) as $local_role_id) {
            $role_text = ilObjRole::_getTranslation(ilObjRole::_lookupTitle($local_role_id));
            $role_options[$role_text] = $role_text;
        }

        $role = new ilSelectInputGUI($this->lng->txt("role"), "role");
        $role->setOptions($role_options);
        $this->setFilterCommand(ChatController::getCommand(ChatController::CMD_APPLY_MEMBER_TABLE_FILTER));
        $this->setResetCommand(ChatController::getCommand(ChatController::CMD_RESET_MEMBER_TABLE_FILTER));
        $this->addFilterItem($name);
        $this->addFilterItem($role);

        $name->readFromSession();
        $role->readFromSession();

        parent::initFilter();
    }
}
