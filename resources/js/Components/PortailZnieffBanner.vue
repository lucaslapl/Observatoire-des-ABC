<script setup>
import { PORTAIL_ZNIEFF_URL } from '../utils/portailZnieff.js';

defineProps({
    texte: {
        type: String,
        default: 'Les ZNIEFF ont aussi leur espace sur znieff.fr →',
    },
    url: { type: String, default: PORTAIL_ZNIEFF_URL },
});
</script>

<template>
    <div class="alert alert-success py-2 px-3 small mb-3" role="note">
        {{ texte }}
        <a :href="url" target="_blank" rel="noopener" class="alert-link">znieff.fr</a>
    </div>
</template>
