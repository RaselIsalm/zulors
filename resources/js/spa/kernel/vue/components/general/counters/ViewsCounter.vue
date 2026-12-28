<template>
    <button v-if="enabled" type="button" class="inline-flex items-center gap-1" :aria-label="$t('labels.views')" @click.stop="open">
        <SvgIcon name="eye" classes="size-4 text-lab-tr" />
        <span class="text-lab-sc text-par-s font-mono">{{ counterValue }}</span>
    </button>
    <component v-else :is="postHash ? 'RouterLink' : 'div'" :to="postHash ? {name:'publication_index',params:{hash_id:postHash}} : undefined"
        :aria-label="postHash ? $t('labels.views') : undefined" class="inline-flex items-center gap-1" @click.stop>
        <SvgIcon name="eye" classes="size-4 text-lab-tr" /><span class="text-lab-sc text-par-s font-mono">{{ counterValue }}</span>
    </component>
    <Teleport to="body">
        <dialog ref="dialog" class="post-insights rounded-2xl border border-bord-pr bg-bg-pr p-5 text-lab-pr2 shadow-xl" @click.self="close" @cancel.prevent="close">
            <div class="flex items-center justify-between gap-5"><h2 class="text-lg font-semibold">{{ $t('labels.views') }}</h2><button type="button" aria-label="Close insights" @click="close">✕</button></div>
            <p v-if="loading" role="status" class="py-6">Loading…</p>
            <div v-else-if="error" class="py-4"><p role="alert">{{ error }}</p><button type="button" class="mt-3 underline" @click="load">Retry</button></div>
            <template v-else-if="insights">
                <p class="mt-4 text-2xl font-semibold">{{ insights.views }}</p>
                <p class="mt-2 text-sm text-lab-sc">{{ insights.definition }}</p>
                <p v-if="insights.historical_views !== null" class="mt-2 text-sm">Historical views: {{ insights.historical_views }}</p>
                <template v-if="insights.can_view_breakdown">
                    <label class="mt-4 block text-sm">Period <select v-model="days" class="bg-bg-pr" @change="load"><option :value="7">7 days</option><option :value="14">14 days</option><option :value="30">30 days</option></select></label>
                    <dl class="mt-3 grid grid-cols-2 gap-3 text-sm"><dt>Qualified views</dt><dd>{{ insights.qualified_views }}</dd><dt>Unique qualified viewers</dt><dd>{{ insights.qualified_reach }}</dd></dl>
                    <ul class="mt-3 text-sm"><li v-for="row in insights.placements" :key="row.surface">{{ row.surface }}: {{ row.views }}</li></ul>
                </template>
                <RouterLink :to="{name:'publication_index',params:{hash_id:postHash}}" class="mt-4 inline-block text-sm underline" @click="close">Open post</RouterLink>
            </template>
        </dialog>
    </Teleport>
</template>
<script setup>
import {ref,onBeforeUnmount} from 'vue';
import {colibriAPI} from '@/kernel/services/api-client/native/index.js';
const props=defineProps({counterValue:{type:[String,Number],default:0},postHash:String,enabled:Boolean});
const dialog=ref(),loading=ref(false),error=ref(''),insights=ref(null),days=ref(7);
let controller;
async function load(){controller?.abort();controller=new AbortController();loading.value=true;error.value='';
    try{const response=await colibriAPI().userTimeline().params({days:days.value}).withSignal(controller.signal).getFrom(`post/${props.postHash}/insights`);insights.value=response.data.data;}
    catch(e){if(e.code!=='ERR_CANCELED')error.value=e.response?.status===404?'This post is unavailable.':'Could not load insights. Please retry.';}
    finally{loading.value=false;}}
function open(){dialog.value?.showModal();load();}
function close(){controller?.abort();dialog.value?.close();}
onBeforeUnmount(()=>controller?.abort());
</script>
<style scoped>
.post-insights{width:min(28rem,calc(100vw - 2rem));max-height:80dvh;overflow:auto;margin:auto;}
.post-insights::backdrop{background:rgb(0 0 0 / .5);}
</style>
