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

use ILIAS\Plugin\MatrixChat\Form\BaseUserConfigForm;
use ILIAS\Plugin\MatrixChat\Form\ExternalUserConfigForm;
use ILIAS\Plugin\MatrixChat\Form\PluginConfigForm;
use ILIAS\Plugin\MatrixChat\Model\MatrixUserHistory;

class ExternalUserConfigController extends BaseUserConfigController
{
    public function showUserChatConfig(?BaseUserConfigForm $form = null): void
    {
        $this->checkPermission();
        $this->verifyCorrectController();
        self::buildPermanentLink(true);

        $this->injectTabs(self::TAB_USER_CHAT_CONFIG);
        $this->main_tpl->loadStandardTemplate();

        if (!$form) {
            $form = new ExternalUserConfigForm(
                $this,
                $this->user,
                $this->user_config->getMatrixUserId(),
                $this->user_config->getAuthMethod(),
                !$this->matrix_api->userExists($this->buildMatrixUserId())
            );

            $form->setValuesByArray(array_merge(
                $this->user_config->toArray(),
                [
                    "connectedHomeserver" => $this->plugin->getPluginConfig()->getMatrixServerUrl(),
                    "matrixUsername" => $this->buildMatrixUserId(),
                    "matrixAccount" => $this->user_config->getMatrixUserId(),
                    "authMethod" => PluginConfigForm::CREATE_ON_CONFIGURED_HOMESERVER
                ]
            ), true);
        }

        $this->renderToMainTemplate($form->getHTML());
    }

    public function saveUserChatConfig(): void
    {
        $this->checkPermission();
        $this->verifyCorrectController();

        $form = new ExternalUserConfigForm(
            $this,
            $this->user,
            null,
            null,
            !$this->matrix_api->userExists($this->buildMatrixUserId())
        );

        if (!$form->checkInput()) {
            $form->setValuesByPost();
            $this->showUserChatConfig($form);
            return;
        }

        $form->setValuesByPost();

        $auth_method = $form->getInput("authMethod");
        $this->user_config->setAuthMethod($form->getInput("authMethod"));

        if ($auth_method === PluginConfigForm::CREATE_ON_CONFIGURED_HOMESERVER) {
            $matrix_user_id = $this->buildMatrixUserId();

        } else {
            $matrix_user_id = $form->getInput("matrixAccount");
        }

        $this->user_config
            ->setMatrixUserId($matrix_user_id)
            ->save();

        $this->ui_util->sendSuccess($this->plugin->txt("config.user.save.success"));

        if (!$this->matrix_user_history_repo->create(new MatrixUserHistory($this->user->getId(), $matrix_user_id))) {
            $this->logger->warning(sprintf(
                "Unable to create history entry for ilias user with id '%s' setting matrix user to '%s'",
                $this->user->getId(),
                $matrix_user_id
            ));
        }

        $result = $this->processUserRoomAddQueue($this->user);
        if ($result) {
            $this->ui_util->sendInfo($result);
        }
        $this->redirectToCommand(self::CMD_SHOW_USER_CHAT_CONFIG);
    }

    public function buildUsername(): string
    {
        $username = $this->plugin->getPluginConfig()->getExternalUserScheme();
        foreach ($this->plugin->getUsernameSchemeVariables() as $key => $value) {
            $username = str_replace("{" . $key . "}", $value, $username);
        }
        return $username;
    }
}
