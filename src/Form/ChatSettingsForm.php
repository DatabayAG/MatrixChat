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

namespace ILIAS\Plugin\MatrixChat\Form;

use ilFormSectionHeaderGUI;
use ILIAS\DI\Container;
use ILIAS\HTTP\Wrapper\WrapperFactory;
use ILIAS\Plugin\MatrixChat\Enum\PluginAsset;
use ILIAS\Plugin\MatrixChat\Api\MatrixApi;
use ILIAS\Plugin\MatrixChat\Controller\ChatController;
use ILIAS\Plugin\MatrixChat\Enum\RoomCreationLocation;
use ILIAS\Plugin\MatrixChat\Enum\SpaceSelection;
use ILIAS\Plugin\MatrixChat\Utils\UiUtil;
use ilMatrixChatPlugin;
use ilPropertyFormGUI;
use ilRadioGroupInputGUI;
use ilRadioOption;
use ilTextInputGUI;

class ChatSettingsForm extends ilPropertyFormGUI
{
    private readonly ilMatrixChatPlugin $plugin;
    private readonly Container $dic;
    private readonly UiUtil $ui_util;
    private readonly WrapperFactory $http_wrapper;
    private readonly MatrixApi $matrix_api;

    public function __construct(
        private readonly ChatController $controller,
        int $ref_id,
        ?string $matrix_room_id = null,
        ?string $general_matrix_space_name = null,
        ?string $matrix_space_id = null
    ) {
        parent::__construct();
        $this->plugin = ilMatrixChatPlugin::getInstance();
        global $DIC;
        $this->dic = $DIC;
        $this->ui_util = new UiUtil();
        $this->http_wrapper = $this->dic->http()->wrapper();
        $this->matrix_api = $this->plugin->getMatrixApi();

        $this->setTitle($this->plugin->txt("matrix.chat.settings"));

        $this->setFormAction($controller->getCommandLink(
            ChatController::CMD_SHOW_CHAT_SETTINGS,
            ["ref_id" => $ref_id],
            true
        ));

        $room = null;
        if ($matrix_room_id) {
            $room = $this->matrix_api->getRoom($matrix_room_id);
        }

        $room_status = new ilTextInputGUI($this->plugin->txt("config.room.status.title"));
        $room_status->setInfo($this->plugin->txt("config.room.status.info"));
        $room_status->setDisabled(true);
        $this->addItem($room_status);

        if (!$matrix_room_id) {
            $room_status->setValue($this->plugin->txt("config.room.status.disconnected"));

            $this->addCommandButton(
                ChatController::getCommand(ChatController::CMD_CREATE_ROOM),
                $this->plugin->txt("config.room.create")
            );
        } else {
            $this->addCommandButton(
                ChatController::getCommand(ChatController::CMD_SHOW_CONFIRM_DELETE_ROOM),
                $this->plugin->txt("config.room.delete")
            );
        }

        if ($matrix_room_id && !$room) {
            $room_status->setValue($this->plugin->txt("config.room.status.faulty"));
        }

        if ($room) {
            if (!$room->isMember($this->matrix_api->getRestApiUser())) {
                $room_status->setValue($this->plugin->txt("config.room.status.restApiUserMissingInRoom"));
            } else {
                $room_status->setValue($this->plugin->txt("config.room.status.connected"));
            }
        }
        if ($matrix_room_id && $room) {
            $room_name = new ilTextInputGUI($this->plugin->txt("config.room.name"));
            $room_name->setDisabled(true);
            $room_name->setValue($room->getName());
            $this->addItem($room_name);
        }

        if (!$matrix_room_id) {
            $this->addItem($this->buildRoomCreationLocationInput($general_matrix_space_name));
        } elseif ($matrix_space_id) {
            $space = $this->matrix_api->getRoom($matrix_space_id);

            if (!$space) {
                $this->ui_util->sendFailure($this->plugin->txt("config.space.status.faulty"));
            }
            $space_section = new ilFormSectionHeaderGUI();
            $space_section->setTitle($this->plugin->txt("config.room.creationLocation.space"));
            $this->addItem($space_section);

            $space_name = new ilTextInputGUI($this->plugin->txt("config.space.name"));
            $space_name->setDisabled(true);
            $space_name->setValue($space ? $space->getName() : "");
            $this->addItem($space_name);

            $space_id = new ilTextInputGUI($this->plugin->txt("config.space.id"));
            $space_id->setDisabled(true);
            $space_id->setValue(
                $matrix_space_id === $this->plugin->getPluginConfig()->getMatrixSpaceId()
                    ? (
                        $matrix_space_id
                        . " (" . $this->plugin->txt("config.room.creationLocation.space.general.title")
                        . ")"
                    )
                    : $matrix_space_id
            );
            $this->addItem($space_id);
        }
    }

    private function buildRoomCreationLocationInput(?string $matrix_space_name): ilRadioGroupInputGUI
    {
        $room_creation_location = new ilRadioGroupInputGUI(
            $this->plugin->txt("config.room.creationLocation.title"),
            "roomCreationLocation"
        );
        $room_creation_location->setRequired(true);

        $space_option = new ilRadioOption(
            $this->plugin->txt("config.room.creationLocation.space"),
            RoomCreationLocation::SPACE->value
        );

        $space_selection = new ilRadioGroupInputGUI(
            $this->plugin->txt("config.room.creationLocation.space.selection"),
            "spaceSelection"
        );
        $space_selection->setRequired(true);
        $space_selection->addOption(new ilRadioOption(
            $this->plugin->txt("config.room.creationLocation.space.general.title")
            . ($matrix_space_name ? " ($matrix_space_name)" : ""),
            SpaceSelection::GENERAL->value
        ));

        $custom_space_option = new ilRadioOption(
            $this->plugin->txt("config.room.creationLocation.space.custom.title"),
            SpaceSelection::CUSTOM->value
        );

        $space_selection->addOption($custom_space_option);

        $this->dic->ui()->mainTemplate()->addJavaScript(
            $this->plugin->assetsFile(PluginAsset::JS, "longInputInfoAutocompleteFix.js")
        );
        $custom_space_title = new ilTextInputGUI(
            $this->plugin->txt("config.room.creationLocation.space.custom.customSpaceTitle.title"),
            "customSpaceTitle"
        );
        $custom_space_title->setInfo($this->plugin->txt("config.room.creationLocation.space.custom.customSpaceTitle.info"));

        $custom_space_title->setRequired(true);
        $custom_space_title->setDataSource($this->ctrl->getLinkTargetByClass(
            array_values($this->controller->getCtrlClassesForCommand(ChatController::AJAX_CMD_AUTOCOMPLETE_SPACE_NAME)),
            ChatController::getCommand(ChatController::AJAX_CMD_AUTOCOMPLETE_SPACE_NAME),
            null,
            true
        ));
        $custom_space_option->addSubItem($custom_space_title);
        $space_option->addSubItem($space_selection);
        $room_creation_location->addOption($space_option);

        $room_creation_location->addOption(new ilRadioOption(
            $this->plugin->txt("config.room.creationLocation.independent"),
            RoomCreationLocation::INDEPENDENT->value
        ));

        return $room_creation_location;
    }
}
