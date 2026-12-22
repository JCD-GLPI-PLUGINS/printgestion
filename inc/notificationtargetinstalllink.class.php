<?php
/**
 * PluginPrintgestionNotificationTargetInstalllink — notification native du code demandé sur la page d'un lien de
 * téléchargement de l'installeur (PluginPrintgestionInstalllink).
 *
 * Un seul événement, installlink_code, à une seule adresse : celle que le technicien a donnée en créant le lien, passée
 * par l'appelant. Envoi immédiat, résultat lu par PluginPrintgestionNotify::raise() : un code qui n'est pas parti est
 * annulé, et la page le dit.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionNotificationTargetInstalllink extends NotificationTarget {

    public function getEvents() {
        return [
            PluginPrintgestionInstalllink::EVENT => __('Code demandé par le client sur la page de téléchargement de l\'installeur', 'printgestion'),
        ];
    }

    public function getEventsToSendImmediately(): array {
        return [PluginPrintgestionInstalllink::EVENT];
    }

    /** Sujet tel que le gabarit l'écrit, sans préfixe [GLPI] : comme les autres mails du plugin aux clients. */
    public function getSubjectPrefix($event = '') {
        return '';
    }

    /**
     * Le corps porte le code : GLPI le chiffre dans sa file d'attente et ne le montre à personne, comme pour ses propres
     * mails de réinitialisation de mot de passe.
     */
    public function canNotificationContentBeDisclosed(string $event): bool {
        return false;
    }

    public function addAdditionalTargets($event = '') {
        $this->addTarget(PluginPrintgestionNotify::GIVEN_RECIPIENTS, __('Client à qui le lien a été donné (Print Gestion)', 'printgestion'));
    }

    public function addSpecificTargets($data, $options) {
        PluginPrintgestionNotify::addSpecificRecipients($this, $data, $options);
    }

    public function addDataForTemplate($event, $options = []) {
        $tags = PluginPrintgestionNotify::getDefaultTags();
        $tags['##printgestion.code##'] = (string) ($options['code'] ?? '');
        $this->data = array_merge($this->data, $tags);
    }

    public function getTags() {
        PluginPrintgestionNotify::addTags($this);
        asort($this->tag_descriptions);
        return $this->tag_descriptions;
    }

    static function uninstall(Migration $migration) {
        global $DB;

        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_notifications', 'WHERE' => ['itemtype' => PluginPrintgestionInstalllink::class]]) as $row) {
            (new Notification())->delete(['id' => (int) $row['id']], true);
        }
        return true;
    }
}
