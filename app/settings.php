<?php

declare(strict_types=1);

function render_settings_page(): never
{
    global $settings;

    require_role(['admin']);
    header_html('Réglages');
    ?>
    <section class="panel narrow">
        <h2>Établissement et notation</h2>
        <form method="post">
            <input type="hidden" name="_token" value="<?= csrf() ?>">
            <input type="hidden" name="action" value="save_settings">
            <label>
                Nom de l’établissement
                <input required name="school_name" value="<?= e($settings['school_name']) ?>">
            </label>
            <label>
                Adresse
                <textarea name="school_address"><?= e($settings['school_address']) ?></textarea>
            </label>
            <fieldset>
                <legend>Identité officielle (registres et envois aux mairies)</legend>
                <label>
                    Nom officiel
                    <input name="official_name" value="<?= e($settings['official_name'] ?? '') ?>" placeholder="École et Collège Sainte-Charlotte">
                </label>
                <div class="form-row">
                    <label>
                        RNE / UAI
                        <input name="rne_uai" value="<?= e($settings['rne_uai'] ?? '') ?>" maxlength="20">
                    </label>
                    <label>
                        Téléphone
                        <input name="school_phone" value="<?= e(phone_display($settings['school_phone'] ?? null)) ?>">
                    </label>
                </div>
                <div class="form-row">
                    <label>
                        Code postal
                        <input name="school_postal_code" value="<?= e($settings['school_postal_code'] ?? '') ?>">
                    </label>
                    <label>
                        Ville
                        <input name="school_city" value="<?= e($settings['school_city'] ?? '') ?>">
                    </label>
                </div>
                <label>
                    E-mail de l’établissement
                    <input type="email" name="school_email" value="<?= e($settings['school_email'] ?? '') ?>">
                </label>
            </fieldset>
            <label>
                Mode de notation
                <select name="grading_mode">
                    <option value="flexible" <?= $settings['grading_mode'] === 'flexible' ? 'selected' : '' ?>>
                        Flexible : barème libre et normalisation
                    </option>
                    <option value="forced_20" <?= $settings['grading_mode'] === 'forced_20' ? 'selected' : '' ?>>
                        Toujours saisir sur 20
                    </option>
                </select>
            </label>
            <label>
                Décimales affichées
                <input type="number" min="0" max="3" name="decimals" value="<?= e($settings['decimals']) ?>">
            </label>
            <label>
                Nombre maximal de caractères d’une appréciation
                <input
                    type="number"
                    min="50"
                    max="2000"
                    name="comment_max_length"
                    value="<?= e($settings['comment_max_length'] ?? 500) ?>"
                >
            </label>
            <button>Enregistrer</button>
        </form>
    </section>
    <section class="panel narrow">
        <h2>Messagerie (envois officiels)</h2>
        <p class="muted">Les paramètres SMTP et IMAP se règlent dans le fichier <code>.env</code> du serveur, jamais dans la base de données.</p>
        <p class="list-row"><span>Envoi SMTP</span><span class="tag"><?= mail_is_configured() ? 'Configuré (' . e(env('MAIL_HOST')) . ')' : 'Non configuré' ?></span></p>
        <p class="list-row"><span>Copie dans « Éléments envoyés »</span><span class="tag"><?= mail_sent_copy_enabled() ? 'Activée' : 'Désactivée' ?></span></p>
    </section>
    <?php
    footer_html();
    exit;
}
