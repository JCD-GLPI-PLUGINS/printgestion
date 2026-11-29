<?php
/**
 * PluginPrintgestionNotificationTargetReadingrequest — notifications natives du relevé demandé au client.
 *
 * Événements :
 *   - clientreading_request : le mail au contact d'une imprimante sans sonde, avec son lien de saisie personnel
 *                             (destinataires passés par l'appelant : lieu de livraison, utilisateur, entité) ;
 *   - clientreading_overdue : les demandes restées sans relevé, ou sans contact à qui écrire — un seul mail par
 *                             passage (objet vide, liste en option), au rôle Commercial par défaut.
 * Envoi immédiat, résultat lu par PluginPrintgestionNotify::raise().
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionNotificationTargetReadingrequest extends NotificationTarget {

    public function getEvents() {
        return [
            'clientreading_request' => __('Relevé demandé au contact d\'une imprimante sans sonde (lien de saisie)', 'printgestion'),
            'clientreading_overdue' => __('Relevés demandés restés sans réponse : clients à appeler (un mail par passage)', 'printgestion'),
        ];
    }

    public function getEventsToSendImmediately(): array {
        return ['clientreading_request', 'clientreading_overdue'];
    }

    /** Sujet tel que le gabarit l'écrit, sans préfixe [GLPI] : les sujets des mails du plugin ne changent pas. */
    public function getSubjectPrefix($event = '') {
        return '';
    }

    public function addAdditionalTargets($event = '') {
        PluginPrintgestionNotify::addRoleTargets($this);
        $this->addTarget(PluginPrintgestionNotify::GIVEN_RECIPIENTS, __('Contact de l\'imprimante : lieu de livraison, utilisateur, entité (Print Gestion)', 'printgestion'));
    }

    public function addSpecificTargets($data, $options) {
        PluginPrintgestionNotify::addSpecificRecipients($this, $data, $options);
    }

    public function addDataForTemplate($event, $options = []) {
        $tags = PluginPrintgestionNotify::getDefaultTags();
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

        if ($event === 'clientreading_request') {
            $tags['##printgestion.printer##']  = (string) ($options['printer'] ?? '');
            $tags['##printgestion.location##'] = (string) ($options['location'] ?? '') !== '' ? (string) $options['location'] : '—';
            $tags['##printgestion.link##']     = (string) ($options['link'] ?? '');
        } elseif ($event === 'clientreading_overdue') {
            $items = array_values((array) ($options['items'] ?? []));
            $max   = PluginPrintgestionReadingrequest::MAIL_LIST_MAX;
            $lines = [];
            foreach (array_slice($items, 0, $max) as $item) {
                $lines[] = '<strong>' . $esc($item['printer']) . '</strong> — ' . $esc($item['client'])
                    . ((string) $item['location'] !== '' ? ' — ' . $esc($item['location']) : '')
                    . ' — ' . $esc((string) $item['emails'] !== ''
                        ? sprintf(__('demandé il y a %1$d j à %2$s', 'printgestion'), (int) $item['days'], (string) $item['emails'])
                        : __('aucun contact connu : relevé à demander par téléphone', 'printgestion'));
            }
            $clients  = array_values(array_unique(array_map(static fn(array $item) => (string) $item['client'], $items)));
            $printers = array_values(array_unique(array_map(static fn(array $item) => (string) $item['printer'], $items)));
            $tags['##printgestion.printers_list##'] = PluginPrintgestionNotify::htmlList($lines, max(0, count($items) - $max));
            $tags['##printgestion.count##']         = (string) count($items);
            $tags['##printgestion.printer##']       = count($printers) > 1 ? sprintf(__('%d imprimantes', 'printgestion'), count($printers)) : (string) ($printers[0] ?? '');
            $tags['##printgestion.client##']        = count($clients) > 1 ? sprintf(__('%d clients', 'printgestion'), count($clients)) : (string) ($clients[0] ?? '');
        }
        $this->data = array_merge($this->data, PluginPrintgestionNotify::withLevelPercent($tags));
    }

    public function getTags() {
        PluginPrintgestionNotify::addTags($this);
        asort($this->tag_descriptions);
        return $this->tag_descriptions;
    }

    static function uninstall(Migration $migration) {
        global $DB;

        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_notifications', 'WHERE' => ['itemtype' => PluginPrintgestionReadingrequest::class]]) as $row) {
            (new Notification())->delete(['id' => (int) $row['id']], true);
        }
        return true;
    }
}
