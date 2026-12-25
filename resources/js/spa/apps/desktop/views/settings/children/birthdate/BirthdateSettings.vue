<template>
    <div class="mb-8">
        <PageTitle v-bind:hasBack="true" v-bind:titleText="$t('settings.birth_date_settings')"></PageTitle>
    </div>
    <div v-if="state.isLoading" class="block">
        <div class="flex-center h-96">
            <PrimarySpinAnimation></PrimarySpinAnimation>
        </div>
    </div>
    <div v-else-if="state.loadFailed" class="block py-8 text-center">
        <p class="mb-3 text-par-m text-lab-sc">{{ $t('labels.something_went_wrong') }}</p>
        <button type="button" class="text-par-m font-medium text-brand-900 underline" v-on:click="loadSettings">
            {{ $t('labels.retry') }}
        </button>
    </div>
    <div v-else class="block">
        <div class="mb-8">
            <h6 class="text-par-m text-lab-sc">
                {{ $t('settings.forms.personal_info.birth_date_helper', { app_name: $embedder('config.app.name') }) }}   
            </h6>
        </div>
    
        <form v-on:submit.prevent="submitForm">
            <div class="mb-6">
                <div class="flex gap-4">
                    <div class="w-4/12">
                        <SelectInput
                            v-model="formData.birth_date.month"
                            v-bind:labelText="$t('labels.month')"
                        v-bind:options="calendar.months">
                        </SelectInput>
                    </div>
                    <div class="w-4/12">
                        <SelectInput
                            v-model="formData.birth_date.day"
                            v-bind:labelText="$t('labels.day')"
                        v-bind:options="calendar.days">
                        </SelectInput>
                    </div>
                    <div class="w-4/12">
                        <SelectInput
                            v-model="formData.birth_date.year"
                            v-bind:labelText="$t('labels.year')"
                        v-bind:options="calendar.years">
                        </SelectInput>
                    </div>
                </div>
                
            </div>
            <div class="mb-10">
                <SectionToggle
                    iconName="shield-01"
                    v-model="formData.birthdate_privacy"
                    v-bind:captionText="$t('settings.forms.birth_date.privacy_helper')"
                v-bind:titleText="$t('labels.privacy')"></SectionToggle>
            </div>
            <div class="block mb-16">
                <PrimaryPillButton v-bind:loading="state.isSubmitting" buttonType="submit" v-bind:buttonText="$t('labels.save_changes')"></PrimaryPillButton>
            </div>
        </form>
    </div>
</template>

<script>
    import { defineComponent, reactive, ref, onMounted } from 'vue';
    import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

    import PageTitle from '@D/components/layout/PageTitle.vue';
    import SelectInput from '@D/components/forms/SelectInput.vue';
    import PrimaryPillButton from '@D/components/inter-ui/buttons/PrimaryPillButton.vue';
    import SectionToggle from '@D/components/forms/SectionToggle.vue';

    export default defineComponent({
        setup: function() {
            const state = reactive({
                isLoading: true,
                isSubmitting: false,
                loadFailed: false
            });
            const calendar = ref({});
            const formData = ref({});

            const loadSettings = async () => {
                state.isLoading = true;
                state.loadFailed = false;

                try {
                    const response = await colibriAPI().userSettings().getFrom('personal/birthdate');
                    let settings = response.data.data;

                    calendar.value = settings.calendar;
                    formData.value.birth_date = settings.birth_date;
                    formData.value.birthdate_privacy = settings.privacy_settings.birthdate_privacy;

                } catch (error) {
                    state.loadFailed = true;
                    toastError(error.response?.data?.message || __t('labels.something_went_wrong'));
                } finally {
                    state.isLoading = false;
                }
            };

            onMounted(loadSettings);

            return {
                state: state,
                formData: formData,
                calendar: calendar,
                loadSettings: loadSettings,
                submitForm: async() => {
                    if (state.isSubmitting === false) {
                        state.isSubmitting = true;

                        await colibriAPI().userSettings().with(formData.value).putTo('personal/birthdate/update').then((response) => {
                            toastSuccess(__t('toast.forms.changes_saved'));
                        }).catch((error) => {
                            if(error.response) {
                                toastError(error.response.data.message);
                            }
                        });

                        state.isSubmitting = false;
                    }
                }
            }
        },
        components: {
            PrimaryPillButton: PrimaryPillButton,
            SelectInput: SelectInput,
            SectionToggle: SectionToggle,
            PageTitle: PageTitle
        }
    });
</script>
