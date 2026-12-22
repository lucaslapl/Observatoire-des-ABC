<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import Layout from '../Components/Layout.vue';
import Seo from '../Components/Seo.vue';

const page = usePage();
const site = computed(() => page.props.site || {});
</script>

<template>
    <Layout>
        <Seo
            title="Politique de confidentialité"
            description="Politique de confidentialité de l'Observatoire des ABC : cookies, mesure d'audience, contributions et données."
        />
        <div class="container py-4 doc-content" style="max-width: 760px;">
            <h1 class="h3 mb-4">Politique de confidentialité</h1>

            <h2>Ce que nous collectons</h2>
            <p>
                La consultation de la carte ne nécessite aucune donnée personnelle. L'ajout d'un ABC
                manquant exige un compte dont l'adresse email est vérifiée ; une correction sur une
                fiche peut être proposée soit depuis un compte vérifié (publication immédiate),
                soit <strong>sans compte</strong> (canal anonyme, voir ci-dessous).
                À des fins de modération (lutte contre le spam et les propositions malveillantes), l'adresse IP
                et le type de navigateur (user-agent) sont enregistrées avec chaque proposition de compte vérifié ;
                sur le canal anonyme, seule une empreinte irréversible de l'IP est conservée 30 jours.
            </p>
            <p>
                Le <a href="/contact">formulaire de contact</a> collecte une adresse email (obligatoire),
                un nom (facultatif) et votre message ; ils servent uniquement à vous répondre.
            </p>
            <p>
                L'inscription est ouverte à toute personne souhaitant contribuer. Un compte membre
                stocke uniquement : un nom d'utilisateur, une adresse email (vérifiée par envoi d'un
                lien) et un mot de passe haché. Les contributions soumises depuis un compte sont
                associées à celui-ci pour en faciliter la modération et le suivi.
            </p>

            <h2>Contributions sans compte (canal anonyme)</h2>
            <p>
                Vous pouvez proposer une correction sur une fiche ABC <strong>sans créer de compte</strong>.
                Ce canal ne collecte <strong>aucune donnée personnelle</strong> : ni nom, ni email, ni compte.
                Votre proposition est mise en file et publiée uniquement après validation par un
                modérateur ; si elle est validée, elle porte le crédit « Contributeur anonyme ».
                Vous la suivez via un lien individuel à jeton aléatoire (numéro de référence remis
                à l'envoi) et l'<a href="/contributions">historique public des contributions</a>.
            </p>
            <p>
                Aucune adresse IP n'est enregistrée en clair sur ce canal : seule une empreinte
                irréversible (HMAC avec un secret applicatif) est conservée pendant 30 jours
                pour le seul plafond anti-spam, puis purgée automatiquement. Elle ne figure
                jamais dans le journal d'audit, les exports, l'API ni les pages publiques.
                Aucun email ne vous est envoyé, aucune donnée ne permet de vous identifier ou
                de vous contacter. Un défi anti-spam (question simple, à usage unique) protège le
                formulaire, sans service tiers ni cookie supplémentaire.
            </p>

            <h2>Comptes et suppression</h2>
            <p>
                Vous pouvez supprimer votre compte à tout moment depuis votre espace membre
                (après confirmation de votre mot de passe). La suppression efface le compte ;
                les contributions déjà enregistrées sont conservées et deviennent anonymes,
                car elles constituent un travail de vérification utile à la qualité des données.
                Les comptes administrateur et modérateur restent réservés aux personnes habilitées.
            </p>
            <p>
                Vous pouvez également choisir, depuis votre espace membre, de rendre vos
                contributions anonymes : votre nom n'apparaît alors plus dans les espaces
                publics (journal des mises à jour, historique des projets). Les administrateurs
                et modérateurs conservent l'accès à l'identité des contributions pour la modération.
            </p>

            <h2>Cookies & mesure d'audience</h2>
            <p>
                Ce site utilise une mesure d'audience anonyme (Matomo, auto-hébergé) : statistiques
                de fréquentation agrégées, sans revente ni recoupement de données. Au titre de
                l'exemption dédiée à la mesure d'audience (RGPD), elle est active par défaut —
                vous pouvez vous y opposer à tout moment via le lien « Cookies » présent en pied
                de page de chaque page. Votre choix est mémorisé dans votre navigateur (stockage
                local, clé « abc-consent »).
            </p>
            <p>
                Par ailleurs, deux cookies techniques strictement nécessaires au fonctionnement du
                site sont posés, sans consentement préalable au sens des textes sur les cookies :
            </p>
            <ul>
                <li>
                    le <strong>cookie de session</strong> : il identifie votre session (formulaire
                    de contact, espace membre, panneau d'administration). Il expire après une
                    période d'inactivité et à la déconnexion ;
                </li>
                <li>
                    le cookie <strong>« se souvenir de moi »</strong> (<code>remember_web_…</code>) :
                    posé uniquement si vous cochez la case correspondante lors de la connexion, il
                    vous garde identifié sur cet appareil pendant plusieurs années ou jusqu'à la
                    déconnexion. Vous pouvez le supprimer à tout moment en vous déconnectant ou
                    depuis votre navigateur.
                </li>
            </ul>
            <p>
                Ces cookies ne servent à aucune mesure d'audience ni à aucun partage avec des tiers.
            </p>

            <h2>Conservation des données</h2>
            <p>
                Les contributions et leurs métadonnées de modération (adresse IP, user-agent) sont conservées
                pendant toute la durée nécessaire à la modération des propositions. L'empreinte d'IP du canal
                anonyme est purgée automatiquement après 30 jours (aucune donnée ne pouvant vous identifier
                n'est conservée au-delà). Les comptes sont conservés
                jusqu'à leur suppression par leur titulaire. Les messages de contact sont conservés le temps de
                leur traitement, dans la boîte mail du destinataire.
            </p>

            <h2>Vos droits</h2>
            <p>
                Vous disposez d'un droit d'accès, de rectification et de suppression des données vous concernant.
                Pour l'exercer, écrivez-nous via le <a href="/contact">formulaire de contact</a> ; pour vos
                données de compte, vous pouvez aussi agir directement depuis votre espace membre
                (mot de passe, suppression du compte). Vous pouvez introduire une réclamation auprès de la
                CNIL (<a href="https://www.cnil.fr" rel="noopener" target="_blank">cnil.fr</a>).
            </p>
        </div>
    </Layout>
</template>
