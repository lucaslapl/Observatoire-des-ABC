<script setup>
import { computed } from 'vue';

/* Bloc « Sources » partagé par les pages affichant du patrimoine écologique :
   liste structurée des référentiels INPN utilisés, avec la version de chaque
   base, plutôt qu'une phrase en ligne. */
const props = defineProps({
    versions: {
        type: Object,
        default: () => ({}),
    },
});

const lignes = computed(() => {
    const v = props.versions || {};
    const liste = [];
    if (v.znieff) liste.push({ nom: 'ZNIEFF', detail: v.znieff });
    if (v.natura) liste.push({ nom: 'Sites Natura 2000', detail: v.natura });
    if (v.aires) liste.push({ nom: 'Aires protégées', detail: v.aires });
    return liste;
});
</script>

<template>
    <div v-if="lignes.length" class="small text-muted">
        <span class="d-block">
            Sources :
            <a href="https://inpn.mnhn.fr" target="_blank" rel="noopener">INPN</a>
            (Muséum national d'Histoire naturelle), données factuelles telles que publiées dans les référentiels :
        </span>
        <ul class="mb-0 ps-3">
            <li v-for="l in lignes" :key="l.nom">
                <strong>{{ l.nom }}</strong> — {{ l.detail }}
            </li>
        </ul>
    </div>
</template>
