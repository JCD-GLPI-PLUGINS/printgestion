<?php
/**
 * Génère docs/apercu_gabarits.html à partir des définitions
 * réelles de hook.php — aucun accès BDD, exécutable en CLI :
 *
 *   php tools/generate_apercu.php
 *
 * Chaque gabarit est rendu avec des balises d'exemple (variante simple et/ou
 * multi selon les usages réels du code). Conditions et listes des modèles
 * (##IF…##, ##FOREACH…##) rendues comme par GLPI.
 */

define('GLPI_ROOT', dirname(__DIR__));
require __DIR__ . '/../inc/mailtemplate.class.php';
require __DIR__ . '/../hook.php';

$templates = plugin_printgestion_template_definitions();

// ── Jeux de balises d'exemple ────────────────────────────────────────────────
$li = function (array $lines, string $suffix = ''): string {
    // Même forme que PluginPrintgestionNotify::htmlList().
    $html = '<ul style="margin:0;padding-left:20px">';
    foreach (array_merge($lines, $suffix !== '' ? [$suffix] : []) as $l) {
        $html .= '<li style="margin:0 0 4px">' . $l . '</li>';
    }
    return $html . '</ul>';
};

// Demande d'envoi : les mêmes lignes pour ses trois mails.
$demande = [
    '##demande.id##'           => '12',
    '##demande.name##'         => 'Demande ACME SARL',
    '##demande.status##'       => 'Proposée',
    '##demande.entity##'       => 'ACME SARL',
    '##demande.deliverymode##' => 'Envoi direct au client',
    '##demande.site##'         => 'Siège',
    '##demande.days##'         => '3',
    '##demande.lines.count##'  => '2',
    '##demande.url##'          => 'https://glpi.exemple.test/demande',
    'lines'                    => [
        ['##line.printer##' => 'Canon iR-ADV C3530i', '##line.toner##' => 'Toner noir', '##line.cartridge##' => 'C-EXV 49 Noir', '##line.quantity##' => '1', '##line.contract##' => 'Sous contrat'],
        ['##line.printer##' => 'Canon iR-ADV C3530i', '##line.toner##' => 'Toner cyan', '##line.cartridge##' => 'C-EXV 49 Cyan', '##line.quantity##' => '1', '##line.contract##' => 'Sous contrat'],
    ],
];
$probes = [['##probe.name##' => 'PCSONDE', '##probe.entity##' => 'ACME SARL', '##probe.host##' => 'PCSONDE', '##probe.version##' => '1.20', '##probe.lastcontact##' => '12/12/2026 08:10', '##probe.url##' => 'https://glpi.exemple.test/sonde']];

$variants = [
    'gabarit_planif' => [
        [
            'title'   => 'Envoi SIMPLE (1 cartouche, 1 client) — « Envoyer cartouche », groupe de 1, commande de 1',
            'balises' => [
                '##printgestion.client##'    => 'Client test &gt; Site test A',
                '##printgestion.printer##'   => 'Canon iR-ADV C3530i',
                '##printgestion.toner##'     => 'Toner noir',
                '##printgestion.levelpercent##' => '8 %',
                '##printgestion.days##'      => '4',
                '##printgestion.cartridge##' => 'C-EXV 49 Noir',
                '##printgestion.contract##'  => 'CONTRAT-TEST-2026',
                '##printgestion.count##'     => '1',
            ],
        ],
    ],
    'gabarit_planif_group' => [
        [
            'title'      => 'Envoi MULTI (plusieurs cartouches / plusieurs clients) — liste plafonnée à 20 lignes, détail complet dans l\'Excel joint',
            'attachment' => 'Commande_cartouches_10062026_1430_a1b2c3d4.xlsx',
            'balises'    => [
                '##printgestion.client##'          => '9 clients',
                '##printgestion.printer##'         => '12 imprimantes',
                '##printgestion.contract##'        => '',
                '##printgestion.count##'           => '23',
                '##printgestion.cartridges_list##' => $li([
                    '<strong>C-EXV 49 Noir</strong> — ACME SARL — Canon iR-ADV C3530i',
                    '<strong>Toner test cyan</strong> — Collectivité test — Konica C258',
                    '<strong>Toner test noir A</strong> — Client test A — TST-A-01',
                    '<strong>Toner test magenta B</strong> — Client test B — TST-B-01',
                    '<strong>Toner test jaune C</strong> — Site test C1 — TST-SITEC1-01',
                ], '… et 18 autres — détail complet dans le fichier Excel joint'),
            ],
        ],
        [
            'title'   => 'Envoi groupé même imprimante (3 toners d\'un copieur) — mono-client',
            'attachment' => 'Commande_cartouches_10062026_1430_e5f6a7b8.xlsx',
            'balises' => [
                '##printgestion.client##'          => 'Client test &gt; Site test A',
                '##printgestion.printer##'         => 'Canon iR-ADV C3530i',
                '##printgestion.contract##'        => 'CONTRAT-TEST-2026',
                '##printgestion.count##'           => '3',
                '##printgestion.cartridges_list##' => $li([
                    '<strong>C-EXV 49 Noir</strong> — Toner noir — 8% — 4 j',
                    '<strong>C-EXV 49 Cyan</strong> — Toner cyan — 12% — 6 j',
                    '<strong>C-EXV 49 Magenta</strong> — Toner magenta — 15% — 9 j',
                ]),
            ],
        ],
    ],
    'gabarit_achat' => [
        [
            'title'      => 'Commande achats — corps synthétique, TOUT le détail est dans l\'Excel joint (format Gesconso)',
            'attachment' => 'Commande_cartouches_10062026_1430_c9d0e1f2.xlsx',
            'balises'    => [
                '##printgestion.count##'  => '12',
                '##printgestion.client##' => '5 clients',
            ],
        ],
    ],
    'gabarit_commercial' => [
        [
            'title'   => 'Une seule alerte',
            'balises' => [
                '##printgestion.client##'   => 'Client test &gt; Site test A',
                '##printgestion.printer##'  => 'Canon iR-ADV C3530i',
                '##printgestion.toner##'    => 'Toner noir',
                '##printgestion.levelpercent##' => '8 %',
                '##printgestion.days##'     => '4',
            ],
        ],
        [
            'title'   => 'DIGEST cron toner bas (1 seul mail pour toutes les alertes du run)',
            'balises' => [
                '##printgestion.client##'          => '4 clients',
                '##printgestion.printer##'         => '6 imprimantes',
                '##printgestion.toner##'           => '7 toners bas',
                '##printgestion.levelpercent##' => '5 %',
                '##printgestion.days##'            => '2',
                '##printgestion.cartridges_list##' => $li([
                    '<strong>Canon iR-ADV C3530i</strong> — ACME SARL — Toner noir — 8% — 4 j',
                    '<strong>Konica C258</strong> — Collectivité test — Toner cyan — 5% — 2 j',
                    '<strong>TST-A-01</strong> — Client test A — Toner noir — 11% — 6 j',
                    '<strong>TST-B-01</strong> — Client test B — Toner magenta — 14% — 8 j',
                ], '… et 3 autres'),
                '##printgestion.count##'           => '7',
            ],
        ],
    ],
    'gabarit_suivi' => [
        [
            'title'   => 'Suivi de colis (expédition marquée envoyée — transporteur et numéro)',
            'balises' => [
                '##printgestion.client##'   => 'Client test &gt; Site test A',
                '##printgestion.printer##'  => 'Canon iR-ADV C3530i',
                '##printgestion.toner##'    => 'Toner noir',
                '##printgestion.carrier##'  => 'GLS',
                '##printgestion.tracking##' => '00TSTA1X',
            ],
        ],
    ],
    'gabarit_rappel' => [
        [
            'title'   => 'DIGEST cron rappel installation (1 seul mail pour toutes les expéditions en retard)',
            'balises' => [
                '##printgestion.count##'           => '3',
                '##printgestion.printer##'         => '3 imprimantes',
                '##printgestion.client##'          => '2 clients',
                '##printgestion.days##'            => '12',
                '##printgestion.cartridges_list##' => $li([
                    '<strong>Canon iR-ADV C3530i</strong> — ACME SARL — Toner noir — expédiée il y a 12 j',
                    '<strong>Konica C258</strong> — Collectivité test — Toner cyan — expédiée il y a 9 j',
                    '<strong>HP E87640</strong> — ACME SARL — Toner noir — expédiée il y a 8 j',
                ]),
            ],
        ],
    ],
    'gabarit_courtoisie' => [
        [
            'title'   => 'Courtoisie client — REGROUPÉ par destinataire (3 imprimantes du même contact = 1 seul mail)',
            'balises' => [
                '##printgestion.client##'        => 'Client test &gt; Site test A',
                '##printgestion.printer##'       => 'Canon iR-ADV C3530i, Konica C258, HP E87640',
                '##printgestion.count##'         => '3',
                '##printgestion.printers_list##' => $li([
                    '<strong>Canon iR-ADV C3530i</strong>',
                    '<strong>Konica C258</strong>',
                    '<strong>HP E87640</strong>',
                ]),
            ],
        ],
    ],
    'gabarit_transfert' => [
        [
            'title'   => 'Une alerte transférée, avec un message',
            'balises' => [
                '##printgestion.author##'       => 'Camille Exemple',
                '##printgestion.count##'        => '1',
                '##printgestion.client##'       => 'ACME SARL',
                '##printgestion.printer##'      => 'Canon iR-ADV C3530i',
                '##printgestion.location##'     => 'Accueil',
                '##printgestion.toner##'        => 'Toner noir',
                '##printgestion.levelpercent##' => '8 %',
                '##printgestion.days##'         => '4',
                '##printgestion.cartridge##'    => 'C-EXV 49 Noir',
                '##printgestion.comment##'      => 'Client à rappeler ce matin.',
            ],
        ],
        [
            'title'   => 'Plusieurs alertes transférées ensemble, sans message',
            'balises' => [
                '##printgestion.author##'          => 'Camille Exemple',
                '##printgestion.count##'           => '2',
                '##printgestion.client##'          => '2 clients',
                '##printgestion.printer##'         => '2 imprimantes',
                '##printgestion.comment##'         => '—',
                '##printgestion.cartridges_list##' => $li([
                    '<strong>Canon iR-ADV C3530i</strong> — ACME SARL — Accueil — Toner noir — 8% — 4 j',
                    '<strong>Konica C258</strong> — Collectivité test — Toner cyan — 5% — 2 j',
                ]),
            ],
        ],
    ],
    'gabarit_compteurs' => [
        [
            'title'      => 'Compteurs envoyés à date fixe',
            'attachment' => 'Compteurs_ACME_2026-11.xlsx',
            'balises'    => [
                '##printgestion.client##'        => 'ACME SARL',
                '##printgestion.period##'        => 'novembre 2026',
                '##printgestion.count##'         => '2',
                '##printgestion.printers_list##' => $li([
                    '<strong>Canon iR-ADV C3530i</strong> — N&amp;B : 1 250 pages, couleur : 430 pages',
                    '<strong>HP E87640</strong> — N&amp;B : 820 pages, couleur : 0 pages',
                ]),
            ],
        ],
    ],
    'gabarit_releve_client' => [
        [
            'title'   => 'Un mail par contact, toutes ses imprimantes à relever',
            'balises' => [
                '##printgestion.printer##'       => 'Canon iR-ADV C3530i et HP E87640',
                '##printgestion.printers_list##' => $li(['<strong>Canon iR-ADV C3530i</strong> — Accueil', '<strong>HP E87640</strong> — Comptabilité']),
                '##printgestion.link##'          => 'https://glpi.exemple.test/releve',
            ],
        ],
    ],
    'gabarit_releve_relance' => [
        [
            'title'   => 'Un relevé sans réponse, un relevé à vérifier',
            'balises' => [
                '##printgestion.count##'         => '2',
                '##printgestion.printers_list##' => $li([
                    '<strong>Canon iR-ADV C3530i</strong> — ACME SARL — demandé il y a 8 j à contact@exemple.test',
                    '<strong>HP E87640</strong> — ACME SARL — relevé reçu le 18/12/2026, à vérifier : compteur plus bas que le précédent',
                ]),
            ],
        ],
    ],
    'gabarit_lien_code' => [
        ['title' => 'Code demandé sur la page du lien', 'balises' => ['##printgestion.code##' => '482913']],
    ],
    'gabarit_lien' => [
        [
            'title'   => 'Lien envoyé au client',
            'balises' => [
                '##printgestion.client##'  => 'ACME SARL',
                '##printgestion.link##'    => 'https://glpi.exemple.test/lien',
                '##printgestion.expires##' => '30/12/2026 à 10:00',
            ],
        ],
    ],
    'demande_proposed' => [['title' => 'Demande à valider', 'balises' => $demande]],
    'demande_stale'    => [['title' => 'Relance d\'une demande qui attend', 'balises' => $demande]],
    'demande_exported' => [['title' => 'Demande partie aux Achats', 'balises' => ['##demande.status##' => 'Exportée'] + $demande]],
    'agent_silent'     => [
        ['title' => 'Un mail par entité', 'balises' => ['##alert.entity##' => 'ACME SARL', '##alert.days##' => '7', '##probes.count##' => '1', 'probes' => $probes]],
    ],
    'printer_silent' => [
        [
            'title'   => 'Un mail par entité',
            'balises' => [
                '##alert.entity##'    => 'ACME SARL',
                '##alert.days##'      => '7',
                '##printers.count##'  => '1',
                '##collect.url##'     => 'https://glpi.exemple.test/collecte',
                'printers'            => [['##printer.name##' => 'Canon iR-ADV C3530i', '##printer.ip##' => '192.0.2.20', '##printer.entity##' => 'ACME SARL', '##printer.reason##' => 'Ne répond plus à la sonde', '##printer.lastinventory##' => '01/12/2026 09:00', '##printer.probe##' => 'PCSONDE', '##printer.url##' => 'https://glpi.exemple.test/imprimante']],
            ],
        ],
    ],
    'probe_error' => [
        [
            'title'   => 'Un mail par entité',
            'balises' => [
                '##alert.entity##' => 'ACME SARL',
                '##probes.count##' => '1',
                'probes'           => $probes,
                'errors'           => [['##error.probe##' => 'PCSONDE', '##error.where##' => 'Relevé des imprimantes', '##error.why##' => 'délai dépassé', '##error.since##' => '12/12/2026 08:10']],
            ],
        ],
    ],
    'purchaseorder_not_sent' => [
        [
            'title'   => 'Commande enregistrée, mail non parti',
            'balises' => [
                '##order.date##'     => '22/12/2026 10:00',
                '##order.hours##'    => '26',
                '##order.author##'   => 'Camille Exemple',
                '##order.source##'   => 'Commande directe',
                '##order.lines##'    => '3',
                '##order.attempts##' => '1',
                '##order.error##'    => 'serveur de messagerie injoignable',
                '##order.url##'      => 'https://glpi.exemple.test/expeditions',
            ],
        ],
    ],
];

// ── Rendu ────────────────────────────────────────────────────────────────────
$apply = function (string $text, array $balises): string {
    // Conditions : ##IFbalise##, ##IFbalise=valeur##, et leur ##ELSE…##.
    $conditions = static function (string $text, array $balises) use (&$conditions): string {
        return (string) preg_replace_callback(
            '/##IF([a-z._]+)(?:=(.*?))?##(.*?)##ENDIF\1##(?:##ELSE\1##(.*?)##ENDELSE\1##)?/s',
            static function (array $m) use ($balises, &$conditions): string {
                $value = (string) ($balises["##{$m[1]}##"] ?? '');
                $kept  = ($m[2] !== '' ? $value === $m[2] : !in_array($value, ['', '0'], true)) ? $m[3] : ($m[4] ?? '');
                return $conditions($kept, $balises);
            },
            $text
        );
    };
    $text = (string) preg_replace_callback(
        '/##FOREACH([a-z]+)##(.*?)##ENDFOREACH\1##/s',
        static fn(array $m): string => implode('', array_map(static fn(array $line): string => strtr($conditions($m[2], $line), $line), $balises[$m[1]] ?? [])),
        $text
    );
    $balises = array_filter($balises, 'is_string');
    // Balises non fournies → vides (même comportement que Notify::getDefaultTags())
    return (string) preg_replace('/##[a-z._]+##/', '', strtr($conditions($text, $balises), $balises));
};

$out = '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
    . '<title>Print Gestion — Aperçu des gabarits mail</title>'
    . '<style>'
    . 'body{font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;background:#e9ebee;margin:0;padding:32px;}'
    . 'h1{font-size:22px;color:#1f2937;} h2{font-size:17px;color:#1f2937;margin:40px 0 4px;border-bottom:2px solid #cbd5e1;padding-bottom:6px;}'
    . '.variant{margin:18px 0 30px;} .vtitle{font-size:13px;font-weight:600;color:#475569;margin:0 0 6px;}'
    . '.subject{font-size:13px;background:#fff;border:1px solid #d6dae0;border-radius:6px;padding:8px 12px;margin:0 0 10px;color:#111;}'
    . '.subject b{color:#64748b;font-weight:600;}'
    . '.attach{font-size:12px;color:#155e75;background:#ecfeff;border:1px solid #a5f3fc;border-radius:6px;display:inline-block;padding:4px 10px;margin:0 0 10px;}'
    . '.frame{border:1px dashed #b6bdc7;border-radius:8px;overflow:hidden;}'
    . '.note{font-size:12px;color:#6b7280;margin-bottom:24px;}'
    . '</style></head><body>'
    . '<h1>Print Gestion — Aperçu des gabarits mail</h1>'
    . '<p class="note">Généré par <code>tools/generate_apercu.php</code> à partir des définitions réelles de <code>hook.php</code> ('
    . date('d/m/Y H:i') . '). Les listes des corps de mail sont plafonnées à 20 lignes (« … et N autres ») ; '
    . 'le détail complet part toujours dans le fichier Excel joint quand indiqué.</p>';

foreach ($templates as $field => $tpl) {
    $out .= '<h2>' . htmlspecialchars($tpl['name'], ENT_QUOTES, 'UTF-8')
        . ' <span style="font-weight:400;color:#64748b;font-size:13px;">(' . $field . ')</span></h2>';

    foreach ($variants[$field] ?? [['title' => 'Aperçu', 'balises' => []]] as $v) {
        $subject = $apply($tpl['subject'], $v['balises']);
        $html    = $apply($tpl['html'], $v['balises']);

        $out .= '<div class="variant">'
            . '<p class="vtitle">' . $v['title'] . '</p>'
            . '<div class="subject"><b>Objet :</b> ' . $subject . '</div>';
        if (!empty($v['attachment'])) {
            $out .= '<div class="attach">Pièce jointe : ' . $v['attachment'] . '</div>';
        }
        $out .= '<div class="frame">' . $html . '</div></div>';
    }
}

$out .= '</body></html>';

$target = dirname(__DIR__) . '/docs/apercu_gabarits.html';
file_put_contents($target, $out);
echo "OK — écrit : $target\n";
