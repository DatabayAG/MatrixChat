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

use ilCheckboxGroupInputGUI;
use ilCheckboxInputGUI;
use ilCheckboxOption;
use ilFormSectionHeaderGUI;
use ilGlobalTemplateInterface;
use ILIAS\DI\Container;
use ILIAS\Plugin\MatrixChat\Enum\PluginAsset;
use ILIAS\Plugin\MatrixChat\Controller\BaseUserConfigController;
use ILIAS\Plugin\MatrixChat\Enum\ServerNameDetermination;
use ILIAS\Plugin\MatrixChat\Enum\RoomCreationLocation;
use ilMatrixChatConfigGUI;
use ilMatrixChatPlugin;
use ilNumberInputGUI;
use ilPasswordInputGUI;
use ilPropertyFormGUI;
use ilRadioGroupInputGUI;
use ilRadioOption;
use ilTextInputGUI;
use ilUriInputGUI;

class PluginConfigForm extends ilPropertyFormGUI
{
    private readonly ilMatrixChatPlugin $plugin;
    private readonly Container $dic;
    private readonly ilGlobalTemplateInterface $main_tpl;

    public const string SPECIFY_OTHER_MATRIX_ACCOUNT = "specifyOtherMatrixAccount";
    public const string CREATE_ON_CONFIGURED_HOMESERVER = "createOnConfiguredHomeserver";

    public function __construct()
    {
        parent::__construct();
        $this->plugin = ilMatrixChatPlugin::getInstance();
        $this->dic = $this->plugin->dic;
        $this->main_tpl = $this->dic->ui()->mainTemplate();
        $this->main_tpl->addCss($this->plugin->assetsFile(PluginAsset::CSS, "style.css"));

        $this->setFormAction(
            $this->ctrl->getFormActionByClass(
                ilMatrixChatConfigGUI::class,
                ilMatrixChatConfigGUI::CMD_SHOW_SETTINGS
            )
        );
        $this->setId("{$this->plugin->getId()}_{$this->plugin->getPluginName()}_plugin_config_form");
        $this->setTitle($this->plugin->txt("general.plugin.settings"));

        $server_reachable = $this->plugin->getMatrixApi()->serverReachable();

        $allowed_username_scheme_characters = array_map(static fn($char) => "<span style='color: blue; font-weight: bold'>$char</span>", ["a-z", "0-9", "=", "_", "-", ".", "/", "'"]);

        $this->addGeneralSection();
        $this->addServerSection($server_reachable);
        $this->addAdminUserSection($server_reachable);
        $this->addRestApiUserSection($server_reachable);
        $this->addSchemeSection();
        $this->addExternalUserSection($allowed_username_scheme_characters);
        $this->addLocalUserSection($allowed_username_scheme_characters);
        $this->addRoomSection();

        $this->addCommandButton(ilMatrixChatConfigGUI::CMD_SAVE_SETTINGS, $this->lng->txt("save"));
    }

    protected function addGeneralSection(): void
    {
        $section = new ilFormSectionHeaderGUI();
        $section->setTitle($this->plugin->txt("config.section.general"));
        $this->addItem($section);

        $supported_object_types = new ilCheckboxGroupInputGUI(
            $this->plugin->txt("config.supportedObjectTypes.title"),
            "supportedObjectTypes"
        );
        $supported_object_types->setInfo($this->plugin->txt("config.supportedObjectTypes.info"));

        $supported_object_types->addOption(new ilCheckboxOption(
            $this->lng->txt("crs"),
            "crs"
        ));

        $supported_object_types->addOption(new ilCheckboxOption(
            $this->lng->txt("grp"),
            "grp"
        ));
        $this->addItem($supported_object_types);

        $permanent_link = new ilTextInputGUI($this->plugin->txt("config.chatSettingsPermanentLink.title"));
        $permanent_link->setInfo($this->plugin->txt("config.chatSettingsPermanentLink.info"));
        $permanent_link->setDisabled(true);
        $permanent_link->setValue(BaseUserConfigController::buildPermanentLink());
        $this->addItem($permanent_link);
    }

    protected function addServerSection($server_reachable): void
    {
        $section = new ilFormSectionHeaderGUI();
        if ($server_reachable) {
            $section->setTitle(sprintf(
                $this->plugin->txt("config.section.server.reachable"),
                $this->plugin->txt("matrix.server.reachable")
            ));
        } else {
            $section->setTitle(sprintf(
                $this->plugin->txt("config.section.server.unreachable"),
                $this->plugin->txt("matrix.server.unreachable")
            ));
        }
        $this->addItem($section);

        $matrix_server_url = new ilUriInputGUI($this->plugin->txt("matrix.server.url"), "matrixServerUrl");
        $matrix_server_url->setRequired(true);
        $this->addItem($matrix_server_url);

        $matrix_server_name_determination = new ilRadioGroupInputGUI(
            $this->plugin->txt("matrix.server.server_name.determination.title"),
            "matrixServerNameDetermination"
        );
        $this->addItem($matrix_server_name_determination);

        $matrix_server_name_determination->addOption(new ilRadioOption(
            $this->plugin->txt("matrix.server.server_name.determination.auto.title"),
            ServerNameDetermination::AUTO->value,
            $this->plugin->txt("matrix.server.server_name.determination.auto.info")
        ));

        $server_name_determination_manual = new ilRadioOption(
            $this->plugin->txt("matrix.server.server_name.determination.manual.title"),
            ServerNameDetermination::MANUAL->value,
            $this->plugin->txt("matrix.server.server_name.determination.manual.info")
        );
        $matrix_server_name_determination->addOption($server_name_determination_manual);

        $server_name = new ilTextInputGUI(
            $this->plugin->txt("matrix.server.server_name.title"),
            "matrixServerName"
        );
        $server_name->setRequired(true);
        $server_name->setInfo($this->plugin->txt("matrix.server.server_name.info"));
        $server_name_determination_manual->addSubItem($server_name);
    }

    protected function addAdminUserSection(bool $server_reachable): void
    {
        $section = new ilFormSectionHeaderGUI();
        if ($this->plugin->getMatrixApi()->checkAdminUser()) {
            $section->setTitle(sprintf(
                $this->plugin->txt("config.section.adminAuthentication.valid"),
                $this->plugin->txt("matrix.admin.login.valid")
            ));
        } elseif (!$server_reachable) {
            $section->setTitle(sprintf(
                $this->plugin->txt("config.section.adminAuthentication.invalid"),
                $this->plugin->txt("matrix.server.unreachable")
            ));
        } else {
            $section->setTitle(sprintf(
                $this->plugin->txt("config.section.adminAuthentication.invalid"),
                $this->plugin->txt("matrix.admin.login.invalid")
            ));
        }
        $this->addItem($section);

        $matrix_admin_api_token = new ilPasswordInputGUI($this->plugin->txt("config.admin.apiToken.title"), "matrixAdminApiToken");
        $matrix_admin_api_token->setRequired(true);
        $matrix_admin_api_token->setInfo($this->plugin->txt("config.admin.apiToken.info") . "<br><br>" . $this->plugin->txt("config.cleanedValue.info"));
        $matrix_admin_api_token->setSkipSyntaxCheck(true);
        $matrix_admin_api_token->setRetype(false);
        $this->addItem($matrix_admin_api_token);

        $matrix_admin_password_remove_rate_limit = new ilCheckboxInputGUI(
            $this->plugin->txt("config.removeRateLimit"),
            "matrixAdminPasswordRemoveRateLimit"
        );
        $matrix_admin_password_remove_rate_limit->setInfo($this->plugin->txt("config.removeRateLimit.info"));
        $this->addItem($matrix_admin_password_remove_rate_limit);
    }

    protected function addRestApiUserSection(bool $server_reachable): void
    {
        $section = new ilFormSectionHeaderGUI();
        if ($this->plugin->getMatrixApi()->checkRestApiUser()) {
            $section->setTitle(sprintf(
                $this->plugin->txt("config.section.restApiAuthentication.valid"),
                $this->plugin->txt("matrix.restApiUser.login.valid")
            ));
        } elseif (!$server_reachable) {
            $section->setTitle(sprintf(
                $this->plugin->txt("config.section.restApiAuthentication.invalid"),
                $this->plugin->txt("matrix.server.unreachable")
            ));
        } else {
            $section->setTitle(sprintf(
                $this->plugin->txt("config.section.restApiAuthentication.invalid"),
                $this->plugin->txt("matrix.restApiUser.login.invalid")
            ));
        }
        $this->addItem($section);

        $matrix_rest_api_user_api_token = new ilPasswordInputGUI($this->plugin->txt("config.restApiUser.apiToken.title"), "matrixRestApiUserApiToken");
        $matrix_rest_api_user_api_token->setRequired(true);
        $matrix_rest_api_user_api_token->setInfo($this->plugin->txt("config.restApiUser.apiToken.info") . "<br><br>" . $this->plugin->txt("config.cleanedValue.info"));
        $matrix_rest_api_user_api_token->setSkipSyntaxCheck(true);
        $matrix_rest_api_user_api_token->setRetype(false);
        $this->addItem($matrix_rest_api_user_api_token);

        $matrix_rest_api_user_remove_rate_limit = new ilCheckboxInputGUI(
            $this->plugin->txt("config.removeRateLimit"),
            "matrixRestApiUserRemoveRateLimit"
        );
        $matrix_rest_api_user_remove_rate_limit->setInfo($this->plugin->txt("config.removeRateLimit.info"));
        $this->addItem($matrix_rest_api_user_remove_rate_limit);
    }

    private function addSchemeSection(): void
    {
        $section = new ilFormSectionHeaderGUI();
        $section->setTitle($this->plugin->txt("config.section.user.scheme"));
        $this->addItem($section);

        $truncate_login_variable_length = new ilNumberInputGUI(
            sprintf($this->plugin->txt("config.usernameScheme.truncate.variable"), "LOGIN"),
            "truncateLoginVariableLength"
        );
        $truncate_login_variable_length->setRequired(true);
        $truncate_login_variable_length->setMinValue(0);
        $this->addItem($truncate_login_variable_length);

        $truncate_external_account_variable_length = new ilNumberInputGUI(
            sprintf($this->plugin->txt("config.usernameScheme.truncate.variable"), "EXTERNAL_ACCOUNT"),
            "truncateExternalAccountVariableLength"
        );
        $truncate_external_account_variable_length->setRequired(true);
        $truncate_external_account_variable_length->setMinValue(0);
        $this->addItem($truncate_external_account_variable_length);
    }

    protected function addExternalUserSection(array $allowed_characters): void
    {
        $section = new ilFormSectionHeaderGUI();
        $section->setTitle($this->plugin->txt("config.section.user.external"));
        $this->addItem($section);

        $account_options = new ilCheckboxGroupInputGUI(
            $this->plugin->txt("config.accountOptions.title"),
            "externalUserOptions"
        );

        $create_on_configured_homeserver = new ilCheckboxOption(
            $this->plugin->txt("config.accountOptions.createOnConfiguredHomeserver"),
            self::CREATE_ON_CONFIGURED_HOMESERVER
        );
        $account_options->addOption($create_on_configured_homeserver);

        $username_scheme = new ilTextInputGUI(
            $this->plugin->txt("config.usernameScheme.external"),
            "externalUserScheme"
        );
        $username_scheme->setRequired(true);

        $username_scheme->setInfo(sprintf(
            $this->plugin->txt("config.usernameScheme.info"),
            implode(", ", $allowed_characters),
            "- " . implode("<br>- ", array_map(static fn($variable): string => "<span>{</span>$variable<span>}</span>", array_keys($this->plugin->getUsernameSchemeVariables())))
        ));
        $create_on_configured_homeserver->addSubItem($username_scheme);

        $account_options->addOption(new ilCheckboxOption(
            $this->plugin->txt("config.accountOptions.specifyOtherMatrixAccount"),
            self::SPECIFY_OTHER_MATRIX_ACCOUNT
        ));

        $this->addItem($account_options);
    }

    protected function addLocalUserSection(array $allowed_characters): void
    {
        $section = new ilFormSectionHeaderGUI();
        $section->setTitle($this->plugin->txt("config.section.user.local"));
        $this->addItem($section);

        $account_options = new ilCheckboxGroupInputGUI(
            $this->plugin->txt("config.accountOptions.title"),
            "localUserOptions"
        );

        $create_on_configured_homeserver = new ilCheckboxOption(
            $this->plugin->txt("config.accountOptions.createOnConfiguredHomeserver"),
            self::CREATE_ON_CONFIGURED_HOMESERVER
        );
        $account_options->addOption($create_on_configured_homeserver);

        $username_scheme = new ilTextInputGUI(
            $this->plugin->txt("config.usernameScheme.local"),
            "localUserScheme"
        );
        $username_scheme->setRequired(true);

        $username_scheme->setInfo(sprintf(
            $this->plugin->txt("config.usernameScheme.info"),
            implode(", ", $allowed_characters),
            "- " . implode("<br>- ", array_map(static fn($variable): string => "<span>{</span>$variable<span>}</span>", array_keys($this->plugin->getUsernameSchemeVariables())))
        ));
        $create_on_configured_homeserver->addSubItem($username_scheme);

        $account_options->addOption(new ilCheckboxOption(
            $this->plugin->txt("config.accountOptions.specifyOtherMatrixAccount"),
            self::SPECIFY_OTHER_MATRIX_ACCOUNT
        ));

        $this->addItem($account_options);
    }

    protected function addRoomSection(): void
    {
        $section = new ilFormSectionHeaderGUI();
        $section->setTitle($this->plugin->txt("config.section.room"));
        $this->addItem($section);

        $room_prefix = new ilTextInputGUI(
            $this->plugin->txt("config.room.prefix"),
            "roomPrefix"
        );
        $room_prefix->setInfo(sprintf(
            $this->plugin->txt("config.room.prefix.info"),
            "- " . implode("<br>- ", array_map(static fn($variable): string => "<span>{</span>$variable<span>}</span>", array_keys($this->plugin->getRoomSchemeVariables())))
        ));
        $this->addItem($room_prefix);

        $space_name = new ilTextInputGUI(
            $this->plugin->txt("config.space.name"),
            "matrixSpaceName"
        );
        $space_name->setInfo($this->plugin->txt("config.space.name.info"));
        $this->addItem($space_name);
        $matrix_space_id = new ilTextInputGUI(
            $this->plugin->txt("config.space.id.general"),
            "matrixSpaceId"
        );
        $matrix_space_id->setInfo($this->plugin->txt("config.space.id.general.info"));

        $matrix_space_id->setDisabled(true);
        $this->addItem($matrix_space_id);

        $room_creation_location = new ilRadioGroupInputGUI(
            $this->plugin->txt("config.room.creationLocation.title"),
            "roomCreationLocation"
        );
        $room_creation_location->setRequired(true);
        $room_creation_location->setInfo($this->plugin->txt("config.room.creationLocation.info"));

        $room_creation_location->addOption(new ilRadioOption(
            $this->plugin->txt("config.room.creationLocation.space"),
            RoomCreationLocation::SPACE->value
        ));

        $room_creation_location->addOption(new ilRadioOption(
            $this->plugin->txt("config.room.creationLocation.independent"),
            RoomCreationLocation::INDEPENDENT->value
        ));

        $this->addItem($room_creation_location);

        $enable_room_encryption = new ilCheckboxInputGUI(
            $this->plugin->txt("config.room.encryption.enable.title"),
            "enableRoomEncryption"
        );
        $enable_room_encryption->setInfo($this->plugin->txt("config.room.encryption.enable.info"));
        $this->addItem($enable_room_encryption);

        $modify_participant_power_level = new ilCheckboxInputGUI(
            $this->plugin->txt("config.room.powerLevel.modify.title"),
            "modifyParticipantPowerLevel"
        );
        $modify_participant_power_level->setInfo($this->plugin->txt("config.room.powerLevel.modify.info"));
        $this->addItem($modify_participant_power_level);

        $admin_power_level = new ilNumberInputGUI(
            $this->lng->txt("il_crs_admin") . " | " . $this->lng->txt("il_grp_admin"),
            "adminPowerLevel"
        );
        $modify_participant_power_level->addSubItem($admin_power_level);

        $tutor_power_level = new ilNumberInputGUI(
            $this->lng->txt("il_crs_tutor"),
            "tutorPowerLevel"
        );
        $modify_participant_power_level->addSubItem($tutor_power_level);

        $member_power_level = new ilNumberInputGUI(
            $this->lng->txt("il_crs_member") . " | " . $this->lng->txt("il_grp_member"),
            "memberPowerLevel"
        );
        $modify_participant_power_level->addSubItem($member_power_level);
    }
}
