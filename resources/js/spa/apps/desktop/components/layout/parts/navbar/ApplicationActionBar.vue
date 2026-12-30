<template>
    <div class="pl-6 shrink-0">
        <div class="flex w-medium-avatar flex-col h-full justify-end items-center pb-6">
            <ActionBarButton v-if="hasWSIssue" iconName="signal-03" buttonColor="text-red-900"
                :hasBg="false" :title="$t('labels.retry_realtime')" @click="retry" />
        </div>
    </div>
</template>

<script setup>
import { useWSConnectionStatus } from '@/kernel/vue/composables/ws-status/index.js';
import { retryRealtime } from '@/kernel/websockets/brd/connection.js';
import ActionBarButton from '@D/components/layout/parts/navbar/ActionBarButton.vue';

const { hasWSIssue } = useWSConnectionStatus();

function retry() {
    if (!retryRealtime(window.ColibriBRD?.connector?.pusher)) {
        toastError(__t('labels.realtime_unavailable'));
    }
}
</script>
