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

use ILIAS\Plugin\MatrixChat\Controller\BaseUserConfigController;
use ILIAS\Plugin\MatrixChat\Controller\LocalUserConfigController;
use ilObjUser;
use ilRadioOption;

class LocalUserConfigForm extends BaseUserConfigForm
{
    public function __construct(
        LocalUserConfigController $controller,
        ilObjUser $user,
        ?string $matrix_account_id = null,
        ?string $selected_account_option = null,
        bool $username_available = false
    ) {
        parent::__construct($controller, $user, $matrix_account_id, $selected_account_option, $username_available);
    }

    protected function showCommandButton(bool $reset = false): void
    {
        if ($reset) {
            $this->addCommandButton(
                LocalUserConfigController::getCommand(BaseUserConfigController::CMD_RESET_ACCOUNT_SETTINGS),
                $this->plugin->txt("config.user.resetAccountSettings")
            );
        } else {
            $this->addCommandButton(
                LocalUserConfigController::getCommand(
                    BaseUserConfigController::CMD_SAVE_USER_CHAT_CONFIG
                ),
                $this->lng->txt("save")
            );
        }
    }

    public function getCreateOnConfiguredHomeserverOption(): ilRadioOption
    {
        $radio_option = new ilRadioOption(
            $this->plugin->txt("config.user.method.createOnConfiguredHomeserver"),
            PluginConfigForm::CREATE_ON_CONFIGURED_HOMESERVER
        );

        $radio_option->addSubItem($this->getConnectedMatrixHomeserverInput());
        $matrix_account_input = $this->getMatrixAccountInput(
            "matrix.user.name",
            "matrixUsername",
            true
        );
        $matrix_account_input->setInfo($this->plugin->txt("matrix.user.name.info"));
        $radio_option->addSubItem($matrix_account_input);

        return $radio_option;
    }

    public function getSpecifyOtherMatrixAccountOption(): ilRadioOption
    {
        $radio_option = new ilRadioOption(
            $this->plugin->txt("config.user.method.specifyOtherMatrixAccount"),
            PluginConfigForm::SPECIFY_OTHER_MATRIX_ACCOUNT
        );

        $radio_option->addSubItem($this->getMatrixAccountInput(
            "config.user.method.specifyOtherMatrixAccount.accountName",
            "matrixAccount"
        ));
        return $radio_option;
    }

    protected function onAuthenticated(string $selected_account_option): bool
    {
        if ($selected_account_option === PluginConfigForm::CREATE_ON_CONFIGURED_HOMESERVER) {
            $this->addItem($this->getConnectedMatrixHomeserverInput());
            $this->addItem($this->getMatrixAccountInput("matrix.user.account", "matrixAccount", true));

            $this->showCommandButton(true);
            $this->addCommandButton(
                LocalUserConfigController::getCommand(
                    LocalUserConfigController::CMD_SHOW_PASSWORD_CHANGE
                ),
                $this->plugin->txt("config.user.changeLocalUserPassword.title")
            );
        } else {
            $this->addItem($this->getMatrixAccountInput("matrix.user.account", "matrixAccount", true));
            $this->showCommandButton(true);
        }

        return false;
    }
}
