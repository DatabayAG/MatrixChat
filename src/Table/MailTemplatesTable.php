<?php

/**
 * This file is part of ILIAS, a powerful learning management system
 * published by ILIAS open source e-Learning e.V.
 *
 * ILIAS is licensed with the GPL-3.0,
 * see https://www.gnu.org/licenses/gpl-3.0.en.html
 * You should have received a copy of said license along with the
 * source code, too.
 *
 * If this is not the case or you just want to try ILIAS, you'll find
 * us at:
 * https://www.ilias.de
 * https://github.com/ILIAS-eLearning
 *
 *********************************************************************/

declare(strict_types=1);

namespace ILIAS\Plugin\MatrixChat\Table;

use Generator;
use ILIAS\Data\Order;
use ILIAS\Data\Range;
use ILIAS\DI\Container;
use ILIAS\Plugin\MatrixChat\Controller\MailTemplatesController;
use ILIAS\Plugin\MatrixChat\Model\MailTemplate;
use ILIAS\Plugin\MatrixChat\Repository\MailTemplatesRepository;
use ILIAS\UI\Component\Table\Data;
use ILIAS\UI\Component\Table\DataRetrieval;
use ILIAS\UI\Component\Table\DataRowBuilder;
use ILIAS\UI\Component\Table\Factory as TableFactory;
use ILIAS\UI\Factory as UiFactory;
use ILIAS\UI\Renderer;
use ilLanguage;
use ilMatrixChatPlugin;
use Psr\Http\Message\ServerRequestInterface;

readonly class MailTemplatesTable implements DataRetrieval
{
    private ilLanguage $lng;
    private ilMatrixChatPlugin $plugin;
    private Data $table;
    private UiFactory $ui_factory;
    private Renderer $ui_renderer;
    private TableFactory $ui_table_factory;
    private ServerRequestInterface $request;

    public function __construct(
        private Container $dic,
        private MailTemplatesController $controller,
        private MailTemplatesRepository $repo,
    ) {

        $this->plugin = ilMatrixChatPlugin::getInstance();
        $this->lng = $dic->language();
        $this->ui_factory = $this->dic->ui()->factory();
        $this->ui_table_factory = $this->ui_factory->table();
        $this->ui_renderer = $this->dic->ui()->renderer();
        $this->request = $this->dic->http()->request();

        $this->table = $this->buildTable();
    }

    public function getRows(
        DataRowBuilder $row_builder,
        array $visible_column_ids,
        Range $range,
        Order $order,
        mixed $additional_viewcontrol_data,
        mixed $filter_data,
        mixed $additional_parameters
    ): Generator {
        $table_rows = $this->buildTableRows($this->repo->readAllMappedByLanguageAndTemplateId());

        foreach ($table_rows as $row) {
            yield $row_builder->buildDataRow((string) $row["language"], $row);
        }
    }

    public function getTotalRowCount(mixed $additional_viewcontrol_data, mixed $filter_data, mixed $additional_parameters): ?int
    {
        return count($this->dic->language()->getInstalledLanguages());
    }

    private function buildTable(): Data
    {

        return $this->ui_table_factory->data(
            $this,
            $this->plugin->txt("config.mailTemplates.title"),
            [
                "language" => $this->ui_table_factory->column()
                    ->text($this->lng->txt("language"))
                    ->withIsSortable(false),
                "noMatrixAccount" => $this->ui_table_factory->column()
                    ->text($this->plugin->txt("config.mailTemplates.template.noMatrixAccount"))
                    ->withIsSortable(false),
                "matrixAccount" => $this->ui_table_factory->column()
                    ->text($this->plugin->txt("config.mailTemplates.template.matrixAccount"))
                    ->withIsSortable(false)
            ]
        )
            ->withId("MailTemplatesTable")
            ->withRequest($this->request);
    }
    /**
     * @param array<string, array{matrixAccount: MailTemplate, noMatrixAccount: MailTemplate}> $mail_templates
     * @return list<array{language: string, matrixAccount: string, "noMatrixAccount": string}>
     */
    private function buildTableRows(array $mail_templates): array
    {
        $table_data = [];
        foreach ($mail_templates as $language_id => $mail_template_data) {
            $table_row = [
                "language" => $this->lng->txt("meta_l_$language_id"),
            ];

            foreach ($mail_template_data as $template_id => $mail_template) {
                $button = $this->ui_factory->button()->standard(
                    $this->plugin->txt("config.mailTemplates.template.edit"),
                    $this->controller->getCommandLink(
                        MailTemplatesController::CMD_EDIT_MAIL_TEMPLATE,
                        [
                            "language" => $language_id,
                            "template" => $template_id
                        ]
                    )
                );
                $table_row[$template_id] = $this->ui_renderer->render($button) . (
                    $mail_template->isExists()
                        ? ""
                        : "<span style='color: red;'>" . $this->plugin->txt("config.mailTemplates.template.notConfigured") . "</span>"
                );
            }

            $table_data[] = $table_row;
        }
        return $table_data;
    }

    public function render(): string
    {
        return $this->ui_renderer->render($this->table);
    }
}
