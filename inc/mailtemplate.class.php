<?php
/**
 * PluginPrintgestionMailtemplate — présentation et suivi des modèles de mails du plugin.
 *   - la présentation : la même pour tous les mails (carte blanche, titre, texte, pied), en tableaux et styles en ligne
 *     parce qu'une messagerie ne lit pas les styles de GLPI. Neutre : ni logo ni nom de société. L'administrateur les
 *     ajoute dans le modèle (Configuration → Notifications → Modèles de notifications), le logo dans la case vide à
 *     gauche du titre ;
 *   - la mise à jour : un modèle encore dans l'un des textes livrés par le plugin reçoit le texte actuel, sur place ; un
 *     modèle modifié par l'administrateur n'est jamais réécrit, sauf s'il le demande (« Reprendre le nouveau modèle ») ;
 *   - les images d'un modèle, quand le mail part sans la file de GLPI (la file les intègre elle-même).
 *
 * Copie propre à ce plugin : la même classe existe dans les autres plugins qui envoient des mails, chacun tourne sans
 * les autres.
 *
 * Un modèle est décrit par : ['id' => int, 'label' => string, 'subject' => string, 'html' => string, 'text' => string,
 * 'previous' => string[] (empreintes fingerprint() des textes livrés avant)].
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionMailtemplate
{
    private const FONT = 'font-family:Arial,Helvetica,sans-serif;';

    // ---- Présentation ------------------------------------------------------------------------------------------

    /** Mail complet. Titre, corps et pied sont du HTML ; ils peuvent contenir des balises ##…##. */
    public static function frame(string $title, string $inner, string $foot = ''): string
    {
        $foot = ($foot !== '' ? $foot . '<br>' : '') . 'Message envoyé automatiquement par GLPI.';
        return '<table width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#f5f7fb" style="background-color:#f5f7fb"><tbody><tr><td align="center" style="padding:22px 12px">'
            . '<table width="600" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="width:100%;max-width:600px;background-color:#ffffff;border:1px solid #dadfe5"><tbody>'
            . '<tr><td style="border-bottom:3px solid #2f3f64"><table cellpadding="0" cellspacing="0" border="0"><tbody><tr>'
            // Case du logo : vide, elle sert de marge à gauche du titre.
            . '<td valign="middle" style="' . self::FONT . 'padding:16px 12px;font-size:14px">&nbsp;</td>'
            . '<td valign="middle" style="' . self::FONT . 'padding:20px 28px 20px 0;font-size:18px;line-height:1.3;font-weight:bold;color:#2f3f64;text-align:left">' . $title . '</td>'
            . '</tr></tbody></table></td></tr>'
            . '<tr><td style="' . self::FONT . 'padding:26px 28px 12px;font-size:14px;line-height:1.55;color:#1d273b;text-align:left;word-break:break-word">' . $inner . '</td></tr>'
            . '<tr><td bgcolor="#f5f7fb" style="' . self::FONT . 'padding:14px 28px;background-color:#f5f7fb;border-top:1px solid #dadfe5;font-size:12px;line-height:1.5;color:#5b6270;text-align:left;word-break:break-word">' . $foot . '</td></tr>'
            . '</tbody></table></td></tr></tbody></table>';
    }

    public static function p(string $html): string
    {
        return '<p style="margin:0 0 14px">' . $html . '</p>';
    }

    /** Ce dont parle le mail, sur sa ligne (document, client). */
    public static function strong(string $html): string
    {
        return '<p style="margin:0 0 14px;font-size:16px;font-weight:bold">' . $html . '</p>';
    }

    /** Précision, en petit et en gris. */
    public static function small(string $html): string
    {
        return '<p style="margin:0 0 14px;font-size:13px;color:#5b6270">' . $html . '</p>';
    }

    /** Bloc rempli par une balise qui peut contenir du HTML (liste d'imprimantes…). */
    public static function block(string $html): string
    {
        return '<div style="margin:0 0 14px">' . $html . '</div>';
    }

    /** @param array<array{0:string,1:string}> $rows [libellé, valeur] */
    public static function rows(array $rows): string
    {
        $html = '<table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:2px 0 18px;border-collapse:collapse"><tbody>';
        foreach ($rows as [$label, $value]) {
            $html .= '<tr><td width="36%" valign="top" style="' . self::FONT . 'padding:9px 12px 9px 0;border-bottom:1px solid #e6e9ef;font-size:13px;color:#5b6270">' . $label . '</td>'
                . '<td valign="top" style="' . self::FONT . 'padding:9px 0;border-bottom:1px solid #e6e9ef;font-size:14px;font-weight:bold;color:#1d273b">' . $value . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    public static function button(string $label, string $url): string
    {
        return '<table align="center" cellpadding="0" cellspacing="0" border="0" style="margin:8px auto 22px"><tbody><tr><td align="center" bgcolor="#fec95c" style="background-color:#fec95c;border-radius:6px">'
            . '<a href="' . $url . '" style="' . self::FONT . 'display:inline-block;padding:13px 28px;font-size:14px;font-weight:bold;color:#1d273b;text-decoration:none">' . $label . '</a></td></tr></tbody></table>';
    }

    public static function code(string $code): string
    {
        return '<p style="margin:4px 0 18px;text-align:center;font-size:32px;font-weight:bold;letter-spacing:8px;color:#2f3f64">' . $code . '</p>';
    }

    /** Pied d'un mail à bouton : l'adresse en clair. */
    public static function linkFoot(string $url): string
    {
        return 'Si le bouton ne fonctionne pas, copiez ce lien dans votre navigateur :<br>' . $url;
    }

    /** Version texte d'un mail : une ligne par paragraphe, l'adresse des boutons écrite en clair. */
    public static function text(string $html): string
    {
        $html = (string) preg_replace('~<a\b[^>]*href="([^"]*)"[^>]*>(.*?)</a>~is', '$2 : $1', $html);
        $html = str_replace(['</p>', '</div>', '</tr>', '</li>', '<br>', '<br />', '</td>'], ["\n", "\n", "\n", "\n", "\n", "\n", ' '], $html);
        $text = str_replace("\u{A0}", ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return trim((string) preg_replace(['/[ \t]+/', '/ *\n\s*/'], [' ', "\n"], $text));
    }

    // ---- Suivi des modèles -------------------------------------------------------------------------------------

    /** Texte par défaut (sans langue) d'un modèle, sinon sa première traduction. */
    public static function translation(int $templates_id): ?array
    {
        global $DB;
        $row = null;
        if ($templates_id > 0) {
            foreach ($DB->request(['FROM' => 'glpi_notificationtemplatetranslations', 'WHERE' => ['notificationtemplates_id' => $templates_id], 'ORDER' => 'id ASC']) as $r) {
                if ($row === null || ((string) $r['language'] === '' && (string) $row['language'] !== '')) {
                    $row = $r;
                }
            }
        }
        return $row;
    }

    /**
     * Empreinte d'un texte, sans les différences d'enregistrement (espaces, fins de ligne, caractères encodés). Les
     * textes livrés avant sont reconnus par leur empreinte : ils ne restent pas dans le code.
     */
    public static function fingerprint(string $subject, string $html): string
    {
        $clean = static function (string $s): string {
            for ($i = 0; $i < 3; $i++) {
                $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            return (string) preg_replace('/[\s\x{A0}]+/u', '', str_replace(['\\r', '\\n', "\\'", '\\"'], ['', '', "'", '"'], $s));
        };
        return sha1($clean($subject) . '|' . $clean($html));
    }

    /** @return string missing (plus de modèle), current (texte actuel), previous (texte livré avant), custom (modifié) */
    public static function state(array $def): string
    {
        $row = self::translation((int) ($def['id'] ?? 0));
        if ($row === null) {
            return 'missing';
        }
        $print = self::fingerprint((string) $row['subject'], (string) $row['content_html']);
        if ($print === self::fingerprint($def['subject'], $def['html'])) {
            return 'current';
        }
        return in_array($print, $def['previous'] ?? [], true) ? 'previous' : 'custom';
    }

    /** Mise à jour du plugin : le texte actuel remplace, sur place, un texte livré avant et jamais modifié. */
    public static function upgrade(array $defs): void
    {
        foreach ($defs as $def) {
            if (self::state($def) === 'previous') {
                self::write($def);
            }
        }
    }

    /** Écrit le texte actuel du plugin dans le modèle. */
    public static function write(array $def): bool
    {
        $row = self::translation((int) ($def['id'] ?? 0));
        return $row !== null && (bool) (new NotificationTemplateTranslation())->update([
            'id'           => (int) $row['id'],
            'subject'      => $def['subject'],
            'content_html' => $def['html'],
            'content_text' => $def['text'],
        ]);
    }

    /** Crée le modèle avec le texte actuel. @return int son numéro, 0 si GLPI le refuse */
    public static function create(string $name, string $itemtype, string $comment, array $def): int
    {
        $id = (int) (new NotificationTemplate())->add(['name' => $name, 'itemtype' => $itemtype, 'comment' => $comment]);
        if ($id > 0) {
            (new NotificationTemplateTranslation())->add([
                'notificationtemplates_id' => $id,
                'language'                 => '',
                'subject'                  => $def['subject'],
                'content_html'             => $def['html'],
                'content_text'             => $def['text'],
            ]);
        }
        return $id;
    }

    /**
     * Carte « Modèles de mails » de la configuration du plugin : chaque modèle, son état, et de quoi reprendre le texte
     * du plugin quand il a été modifié. Formulaire à part : à placer hors de celui de la page.
     *
     * @param array<string,array> $defs clé => modèle
     */
    public static function card(array $defs, string $action): string
    {
        $can  = Session::haveRight('notification', READ);
        $rows = '';
        foreach ($defs as $key => $def) {
            $state = self::state($def);
            if ($state === 'missing') {
                continue;
            }
            $label = htmlspecialchars($def['label'], ENT_QUOTES);
            if ($can) {
                $label = '<a href="' . htmlspecialchars(NotificationTemplate::getFormURLWithID((int) $def['id']), ENT_QUOTES) . '">' . $label . '</a>';
            }
            $rows .= '<tr><td>' . $label . '</td><td>' . ($state === 'custom' ? 'Modifié, texte conservé' : 'À jour') . '</td><td class="text-end">'
                . ($state === 'custom'
                    ? '<button type="submit" class="btn btn-sm btn-outline-secondary" name="mailtemplate_restore" value="' . htmlspecialchars((string) $key, ENT_QUOTES)
                        . '" onclick="return confirm(\'Remplacer votre texte par celui du plugin ?\')">Reprendre le nouveau modèle</button>'
                    : '')
                . '</td></tr>';
        }
        if ($rows === '') {
            return '';
        }
        return '<form method="post" action="' . htmlspecialchars($action, ENT_QUOTES) . '"><div class="card mb-3">'
            . '<div class="card-header"><h3 class="card-title"><i class="ti ti-mail me-2"></i>Modèles de mails</h3></div>'
            . '<div class="table-responsive"><table class="table card-table table-vcenter"><thead><tr><th>Modèle</th><th>État</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
            . '</div>' . Html::closeForm(false);
    }

    /** Clic sur « Reprendre le nouveau modèle ». @return bool vrai si la page a demandé cette action */
    public static function handlePost(array $defs): bool
    {
        $key = $_POST['mailtemplate_restore'] ?? null;
        if (!is_string($key)) {
            return false;
        }
        $ok = isset($defs[$key]) && self::write($defs[$key]);
        Session::addMessageAfterRedirect($ok ? 'Le modèle a repris le texte du plugin.' : 'Le modèle n\'a pas pu être remplacé.', false, $ok ? INFO : ERROR);
        return true;
    }

    // ---- Images d'un modèle, en envoi direct -------------------------------------------------------------------

    /**
     * Intègre au mail les images d'un modèle qui sont des documents de GLPI, comme le fait la file de GLPI : sans cela,
     * le client voit une image cassée. À appeler avant $email->html().
     */
    public static function embedImages(\Symfony\Component\Mime\Email $email, string $html): string
    {
        $done = [];
        // L'éditeur de GLPI entoure l'image d'un lien vers le document : le client n'y a pas accès.
        $html = (string) preg_replace('~<a\b[^>]*document\.send\.php[^>]*>\s*(<img\b[^>]*>)\s*</a>~i', '$1', $html);
        return (string) preg_replace_callback(
            '~(<img\b[^>]*?\bsrc=)(["\'])[^"\']*document\.send\.php\?docid(?:=|&#61;)(\d+)[^"\']*\2([^>]*>)~i',
            static function (array $m) use ($email, &$done): string {
                $id = (int) $m[3];
                try {
                    if (!isset($done[$id])) {
                        $doc  = new Document();
                        $path = $doc->getFromDB($id) ? GLPI_DOC_DIR . '/' . $doc->fields['filepath'] : '';
                        if ($path === '' || !is_file($path)) {
                            return '';
                        }
                        $size = getimagesize($path);
                        // Largeur demandée dans le modèle : l'image part réduite, pas en taille d'origine.
                        if ($size && preg_match('~\bwidth=["\'](\d+)~i', $m[0], $w) && (int) $w[1] > 0 && (int) $w[1] < $size[0]) {
                            $path = Document::getResizedImagePath($path, (int) $w[1], max(1, (int) round($size[1] * (int) $w[1] / $size[0])));
                        }
                        $name = 'image-' . $id . '.' . (strtolower(pathinfo((string) $doc->fields['filename'], PATHINFO_EXTENSION)) ?: 'png');
                        $email->embedFromPath($path, $name);
                        $done[$id] = $name;
                    }
                } catch (\Throwable $e) {
                    return '';
                }
                return $m[1] . '"cid:' . $done[$id] . '"' . $m[4];
            },
            $html
        );
    }
}
