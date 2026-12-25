<?php
/**
 * PluginPrintgestionNotificationTargetBillingschedule — notification native de l'envoi programmé des compteurs.
 *
 * Événement billing_report : le fichier Excel des compteurs d'un client pour la période écoulée, aux destinataires
 * réglés sur l'envoi (Facturation → Envois programmés), passés par l'appelant. Le fichier est le document rattaché à
 * l'envoi ; la notification le joint (attach_documents). Envoi immédiat, résultat lu par
 * PluginPrintgestionNotify::raise().
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionNotificationTargetBillingschedule extends NotificationTarget {

    public function getEvents() {
        return [
            'billing_report' => __('Compteurs d\'un client envoyés à date fixe, fichier Excel joint', 'printgestion'),
        ];
    }

    public function getEventsToSendImmediately(): array {
        return ['billing_report'];
    }

    /** Sujet tel que le gabarit l'écrit, sans préfixe [GLPI] : les sujets des mails du plugin ne changent pas. */
    public function getSubjectPrefix($event = '') {
        return '';
    }

    public function addAdditionalTargets($event = '') {
        PluginPrintgestionNotify::addRoleTargets($this);
        $this->addTarget(PluginPrintgestionNotify::GIVEN_RECIPIENTS, __('Destinataires réglés sur l\'envoi programmé (Print Gestion)', 'printgestion'));
    }

    public function addSpecificTargets($data, $options) {
        PluginPrintgestionNotify::addSpecificRecipients($this, $data, $options);
    }

    public function addDataForTemplate($event, $options = []) {
        $tags = PluginPrintgestionNotify::getDefaultTags();
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $rows = array_values((array) ($options['rows'] ?? []));
        $max  = PluginPrintgestionBillingschedule::MAIL_LIST_MAX;
        $num  = static fn($value): string => number_format((int) $value, 0, ',', ' ');

        // Les forfaits sont toujours cités : la limite ne coupe que la liste des imprimantes.
        $fees     = array_values(array_filter($rows, [PluginPrintgestionContractfee::class, 'isLine']));
        $printers = array_values(array_filter($rows, static fn(array $row): bool => !PluginPrintgestionContractfee::isLine($row)));

        $lines = [];
        foreach (count($printers) > $max ? array_merge(array_slice($printers, 0, $max), $fees) : $rows as $row) {
            if (PluginPrintgestionContractfee::isLine($row)) {
                $lines[] = '<strong>' . $esc(PluginPrintgestionContractfee::label((string) $row['fee_name'])) . '</strong>'
                    . ((string) $row['segment_label'] !== '' ? ' (' . $esc($row['segment_label']) . ')' : '') . ' — '
                    . $esc(PluginPrintgestionPrinterrate::describeContractPrice((float) $row['contract_price'], (float) $row['months']));
                continue;
            }
            // Une imprimante facturée en deux parties (changement de tarif, de client) : chaque partie avec ses dates ;
            // une ligne à vérifier le dit (le détail est dans le fichier, colonne « À vérifier »).
            $lines[] = '<strong>' . $esc($row['printer_name']) . '</strong>'
                . ((string) ($row['segment_label'] ?? '') !== '' ? ' (' . $esc($row['segment_label']) . ')' : '') . ' — '
                . $esc(sprintf(__('N&B : %1$s pages, couleur : %2$s pages', 'printgestion'), $num($row['pages_nb']), $num($row['pages_color'])))
                . (!empty($row['to_check']) ? ' — ' . $esc(__('à vérifier', 'printgestion')) : '');
        }
        $tags['##printgestion.client##']        = (string) ($options['client'] ?? '');
        $tags['##printgestion.period##']        = (string) ($options['period'] ?? '');
        $tags['##printgestion.count##']         = (string) PluginPrintgestionBillingschedule::countPrinters($rows);
        $tags['##printgestion.printers_list##'] = PluginPrintgestionNotify::htmlList($lines, max(0, count($printers) - $max));
        $this->data = array_merge($this->data, PluginPrintgestionNotify::withLevelPercent($tags));
    }

    public function getTags() {
        PluginPrintgestionNotify::addTags($this);
        asort($this->tag_descriptions);
        return $this->tag_descriptions;
    }

    static function uninstall(Migration $migration) {
        global $DB;

        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_notifications', 'WHERE' => ['itemtype' => PluginPrintgestionBillingschedule::class]]) as $row) {
            (new Notification())->delete(['id' => (int) $row['id']], true);
        }
        return true;
    }
}
