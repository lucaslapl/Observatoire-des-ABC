<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import axios from 'axios';
import { COLOR, DEFAULT_PALETTE_KEY, applyPalette, esc } from '../map/constants.js';

const props = defineProps({
    projet: { type: Object, required: true },
});

/* Mini-carte OpenStreetmap du périmètre : le contour de chaque commune
   géocodée (chargé à la demande, mis en cache côté serveur) sous une
   pastille par commune. Les communes marquées « anomalie » gardent leur
   liseré rouge, comme sur la carte principale. */
const mapRef = ref(null);
const cvdMode = ref(false);

const geoPoints = computed(() => props.projet.communes
    .filter((c) => c.lat != null && c.lon != null && (Number(c.lat) !== 0 || Number(c.lon) !== 0))
    .map((c) => ({ ...c, lat: Number(c.lat), lon: Number(c.lon) })));

let map = null;
let L = null;
let markers = [];
let contourLayers = [];
// M12 : les continuations asynchrones (import Leaflet, requête de contours
// jusqu'à 60 s) ne doivent jamais toucher une carte déjà démontée ou
// remplacée. initSeq invalide les initialisations encore en vol.
let destroyed = false;
let initSeq = 0;
let contoursAbort = null;

/** Détruit la carte et annule la requête de contours en vol (M12). */
function destroyMap() {
    initSeq++;
    contoursAbort?.abort();
    contoursAbort = null;
    if (map) map.remove();
    map = null;
    markers = [];
    contourLayers = [];
}

function addMarkers() {
    const st = props.projet.statut;
    for (const c of geoPoints.value) {
        const m = L.circleMarker([c.lat, c.lon], {
            radius: 6,
            color: c.anomalie ? '#b91c1c' : '#fff',
            weight: c.anomalie ? 2 : 1,
            dashArray: st === 'a_venir' && !c.anomalie ? '1.5,3' : undefined,
            fillColor: COLOR[st] || COLOR.inconnu,
            fillOpacity: 0.9,
        }).addTo(map);
        m.bindTooltip(`<b>${esc(c.libelle)}</b>`, { direction: 'top', offset: [0, -8], className: 'abc-tooltip' });
        markers.push(m);
    }
}

/** Mode daltonien : même palette Okabe-Ito et même préférence que la carte principale. */
function onCvdToggle() {
    cvdMode.value = !cvdMode.value;
    try {
        window.localStorage.setItem('abc.cvd', cvdMode.value ? '1' : '0');
    } catch (e) {
        // stockage indisponible (navigation privée) : la bascule reste valable pour la session
    }
    applyPalette(cvdMode.value ? 'cvd' : DEFAULT_PALETTE_KEY);
    const st = props.projet.statut;
    const couleur = COLOR[st] || COLOR.inconnu;
    for (const m of markers) m.setStyle({ fillColor: couleur });
    for (const l of contourLayers) l.setStyle({ fillColor: couleur, color: l.options.anomalie ? '#b91c1c' : couleur });
}

/* Contours des communes, chargés après le rendu de la carte (lazy) :
   UNE requête batch pour tout le périmètre, mise en cache côté serveur
   (geo_cache, préchauffé par abc:collect / abc:geocode).
   Retourne les bounds des contours dessinés (vide si aucun). */
async function addContours() {
    const st = props.projet.statut;
    const bounds = L.latLngBounds([]);
    let contours = {};
    contoursAbort = new AbortController();
    try {
        // Timeout haut : au premier chargement d'un gros périmètre avec cache
        // froid, le serveur fetch les contours manquants (pool de 12) et peut
        // dépasser 15 s. La carte est déjà cadrée sur les pastilles entre-temps.
        const r = await axios.get(`/api/projets/${encodeURIComponent(props.projet.id)}/contours`, {
            timeout: 60000,
            signal: contoursAbort.signal,
        });
        contours = r.data?.contours ?? {};
    } catch (e) {
        // Indisponible ou annulé (démontage / reconstruction, M12) : les
        // pastilles seules restent affichées.
        return bounds;
    }
    if (destroyed || !map) return bounds;
    for (const c of geoPoints.value) {
        const geometry = contours[c.code] ?? null;
        if (!geometry) continue;
        const layer = L.geoJSON({ type: 'Feature', properties: {}, geometry }, {
            anomalie: c.anomalie,
            style: {
                // Liseré dans la couleur du statut (lisible sur le fond OSM
                // clair, contrairement à un blanc) ; rouge si anomalie.
                color: c.anomalie ? '#b91c1c' : (COLOR[st] || COLOR.inconnu),
                weight: c.anomalie ? 2.5 : 2,
                fillColor: COLOR[st] || COLOR.inconnu,
                fillOpacity: 0.15,
            },
        }).addTo(map);
        contourLayers.push(layer);
        bounds.extend(layer.getBounds());
    }
    return bounds;
}

/** Initialise (ou réinitialise) la mini-carte sur le périmètre courant. */
async function initMap() {
    const seq = ++initSeq;
    if (destroyed || geoPoints.value.length === 0) return;

    let cvdStored = null;
    try {
        cvdStored = window.localStorage.getItem('abc.cvd');
    } catch (e) {
        cvdStored = null;
    }
    if (cvdStored === '1') {
        cvdMode.value = true;
        applyPalette('cvd');
    }

    const [{ default: leaf }] = await Promise.all([import('leaflet')]);
    if (destroyed || seq !== initSeq) return; // démonté ou remplacée pendant l'import (M12)
    L = leaf;

    map = L.map(mapRef.value, { scrollWheelZoom: false, zoomSnap: 0.5 }).setView([46.5, 2.5], 6);
    L.control.scale({ imperial: false, maxWidth: 160 }).addTo(map);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 18,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
    }).addTo(map);

    addMarkers();

    // Cadrage immédiat sur les pastilles (ne pas attendre les contours) :
    // une seule commune → centrée dessus, sinon fitBounds du périmètre.
    const pts = geoPoints.value.map((c) => [c.lat, c.lon]);
    if (pts.length === 1) map.setView(pts[0], 12);
    else map.fitBounds(pts, { padding: [30, 30] });

    // Les contours arrivent en lazy : on recadre alors sur l'union
    // pastilles + contours pour englober tout le périmètre.
    const contourBounds = await addContours();
    if (destroyed || !map || seq !== initSeq) return; // M12
    if (contourBounds.isValid()) {
        const bounds = L.latLngBounds(pts);
        bounds.extend(contourBounds);
        map.fitBounds(bounds, { padding: [30, 30], maxZoom: 14 });
    }
}

onMounted(() => {
    initMap();
});

onBeforeUnmount(() => {
    destroyed = true;
    destroyMap();
});

// M9 : reconstruire la mini-carte quand le projet rechargé change — reload
// Inertia après une correction appliquée, première commune géocodée, statut
// modifié. Auparavant la carte n'était construite qu'au montage : sans point
// géocodé au départ (sortie précoce), elle ne s'initialisait JAMAIS, même
// après l'ajout de la première commune. Signature surveillée : id + statut +
// communes géocodées (code:lat,lon).
watch(
    () => [
        props.projet.id,
        props.projet.statut,
        geoPoints.value.map((c) => `${c.code}:${c.lat},${c.lon}`).join('|'),
    ],
    () => {
        if (destroyed) return;
        destroyMap();
        initMap();
    },
    { flush: 'post' }, // après mise à jour du DOM : le div de carte existe
);
</script>

<template>
    <div class="card shadow-sm projet-map-card">
        <template v-if="geoPoints.length">
            <div class="projet-map-wrap position-relative">
                <div ref="mapRef" class="projet-map"></div>
                <div class="map-north" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 3 5 22 12 16 19 22 12 3" fill="#dc2626"/></svg>
                    <span style="font-size:15px">N</span>
                </div>
                <button
                    type="button"
                    class="map-cvd-btn"
                    :class="{ active: cvdMode }"
                    :aria-pressed="cvdMode ? 'true' : 'false'"
                    title="Couleurs renforcées pour les personnes daltoniennes (palette Okabe-Ito). Préférence mémorisée sur cet appareil."
                    @click="onCvdToggle"
                >
                    <i class="bi bi-universal-access" aria-hidden="true"></i>
                </button>
            </div>
            <div class="card-body pt-3 pb-3">
                <div class="legend-title">Légende</div>
                <div class="d-flex flex-wrap gap-3 small">
                    <span class="legend-item"><span class="chip" style="background:var(--ok, #2d6a4f)"></span>En cours</span>
                    <span class="legend-item"><span class="chip chip-dash"></span>Va débuter</span>
                    <span class="legend-item"><span class="chip" style="background:var(--fini, #8d6e63)"></span>Terminé</span>
                    <span class="legend-item"><span class="chip" style="background:var(--inconnu, #a8a29e)"></span>Statut inconnu</span>
                    <span v-if="projet.communes_anomalies" class="legend-item"><span class="chip chip-ano"></span>Commune écartée (incohérente)</span>
                </div>
                <p class="small text-muted mb-0 mt-2">
                    Pastille : commune du périmètre ({{ geoPoints.length }} géolocalisée(s) sur {{ projet.communes.length }}). Contours : geo.api.gouv.fr. Fond : OpenStreetMap.
                </p>
            </div>
        </template>
        <div v-else class="card-body text-muted small">
            Aucune commune de ce projet n'a pu être géolocalisée : la carte n'est pas disponible.
        </div>
    </div>
</template>

<style scoped>
/* Mini-carte du périmètre : la colonne reste visible pendant le défilement
   de la colonne d'information (grandes fiches, historique long). */
@media (min-width: 992px) {
    .projet-map-card { position: sticky; top: 1rem; }
}
.projet-map { height: 420px; border-radius: calc(0.375rem - 1px) calc(0.375rem - 1px) 0 0; }
.map-north {
    position: absolute; z-index: 1000; top: 84px; left: 12px;
    display: flex; align-items: center; gap: 4px;
    background: rgba(255,255,255,.95); padding: 5px 9px; border-radius: 8px;
    box-shadow: 0 2px 8px rgba(0,0,0,.2);
    border: 1px solid rgba(255,255,255,.8);
    color: #1f2937; font-size: 14px; font-weight: 700; line-height: 1;
}
.map-cvd-btn {
    position: absolute; z-index: 1000; top: 10px; right: 10px;
    display: flex; align-items: center; justify-content: center;
    width: 36px; height: 36px; border: none; border-radius: 8px;
    background: rgba(255,255,255,.92); color: #374151;
    box-shadow: 0 2px 6px rgba(0,0,0,.2);
    cursor: pointer;
}
.map-cvd-btn:hover { background: #fff; color: #111827; box-shadow: 0 3px 10px rgba(0,0,0,.25); }
.map-cvd-btn.active { background: #2d6a4f; color: #fff; }
.map-cvd-btn.active:hover { background: #2d6a4f; color: #fff; }
.legend-title {
    font-size: 10px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase;
    color: #94a3b8; margin-bottom: 5px;
}
.legend-item { display: inline-flex; align-items: center; gap: 6px; color: #374151; line-height: 1.5; }
.chip { width: 11px; height: 11px; border-radius: 50%; display: inline-block; }
.chip-dash { background: transparent; border: 1.5px dashed var(--debut, #689f38); box-sizing: border-box; }
.chip-ano { background: transparent; border: 2px solid #b91c1c; box-sizing: border-box; }

/* Info-bulle Leaflet (éléments créés hors du template : :deep requis). */
:deep(.abc-tooltip) { background: #1f2937; color: #fff; border: none; border-radius: 6px; padding: 4px 8px; font-size: 12px; font-weight: 500; box-shadow: 0 2px 6px rgba(0,0,0,.3); }
:deep(.abc-tooltip)::before { border-top-color: #1f2937; }
</style>
