<template>
	<div class="space-y-3">
		<h4 v-if="showTitle" class="text-par-s font-semibold text-lab-pr2">{{ $t('market.location.title') }}</h4>
		<div>
			<label class="mb-1 block text-cap-l text-lab-sc" for="market-location-country">{{ $t('market.location.country') }}</label>
			<select id="market-location-country" class="h-10 w-full rounded-xl border border-bord-pr bg-bg-pr px-3 text-par-s text-lab-pr2 outline-hidden" :value="filter.country_code || ''" @change="selectCountry($event.target.value)">
				<option value="">{{ $t('market.location.all_countries') }}</option>
				<option v-for="item in countries" :key="item.code" :value="item.code">{{ item.label }}</option>
			</select>
		</div>
		<template v-if="!filter.country_code || filter.country_code === 'BD'">
		<div>
			<label class="mb-1 block text-cap-l text-lab-sc" for="market-location-division">{{ $t('market.location.division') }}</label>
			<select id="market-location-division" class="h-10 w-full rounded-xl border border-bord-pr bg-bg-pr px-3 text-par-s text-lab-pr2 outline-hidden" :value="filter.division_code || ''" @change="selectDivision($event.target.value)">
				<option value="">{{ $t('market.location.all_divisions') }}</option>
				<option v-for="item in divisions" :key="item.code" :value="item.code">{{ item.label }}</option>
			</select>
		</div>
		<div>
			<label class="mb-1 block text-cap-l text-lab-sc" for="market-location-district">{{ $t('market.location.district') }}</label>
			<select id="market-location-district" class="h-10 w-full rounded-xl border border-bord-pr bg-bg-pr px-3 text-par-s text-lab-pr2 outline-hidden" :value="filter.district_code || ''" :disabled="!filter.division_code" @change="selectDistrict($event.target.value)">
				<option value="">{{ $t('market.location.all_districts') }}</option>
				<option v-for="item in districts" :key="item.code" :value="item.code">{{ item.label }}</option>
			</select>
		</div>
		<div>
			<label class="mb-1 block text-cap-l text-lab-sc" for="market-location-upazila">{{ $t('market.location.upazila') }}</label>
			<select id="market-location-upazila" class="h-10 w-full rounded-xl border border-bord-pr bg-bg-pr px-3 text-par-s text-lab-pr2 outline-hidden" :value="filter.upazila_code || ''" :disabled="!filter.district_code" @change="selectUpazila($event.target.value)">
				<option value="">{{ $t('market.location.all_upazilas') }}</option>
				<option v-for="item in upazilas" :key="item.code" :value="item.code">{{ item.label }}</option>
			</select>
		</div>
		<div>
			<label class="mb-1 block text-cap-l text-lab-sc" for="market-location-area">{{ $t('market.location.area') }}</label>
			<input id="market-location-area" v-model.trim="filter.area" class="h-10 w-full rounded-xl border border-bord-pr bg-bg-pr px-3 text-par-s text-lab-pr2 outline-hidden placeholder:text-lab-sc disabled:opacity-60" :placeholder="$t('market.location.area_placeholder')" :disabled="!filter.district_code" list="market-location-area-suggestions" autocomplete="off" @input="onAreaInput">
			<datalist id="market-location-area-suggestions">
				<option v-for="item in areaSuggestions" :key="item.value" :value="item.value">{{ item.label }}</option>
			</datalist>
		</div>
		</template>
		<div v-if="filter.country_code && filter.country_code !== 'BD'">
			<label class="mb-1 block text-cap-l text-lab-sc" for="market-location-city">{{ $t('market.location.city') }}</label>
			<input id="market-location-city" v-model.trim="filter.city" class="h-10 w-full rounded-xl border border-bord-pr bg-bg-pr px-3 text-par-s text-lab-pr2 outline-hidden placeholder:text-lab-sc" :placeholder="$t('market.location.city')" @input="emit('change')">
		</div>
	</div>
</template>

<script>
	import { defineComponent, onMounted, ref } from 'vue';
	import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

	export default defineComponent({
		name: 'MarketplaceLocationFilter',
		props: {
			filter: { type: Object, required: true },
			showTitle: { type: Boolean, default: true }
		},
		emits: ['change'],
		setup(props, { emit }) {
			const divisions = ref([]);
			const countries = ref([]);
			const districts = ref([]);
			const upazilas = ref([]);
			const areaSuggestions = ref([]);
			let areaSearchTimer = null;

			const fetchLocations = async (type, parentCode = null) => {
				try {
					const response = await colibriAPI().marketplace().params({ type, parent_code: parentCode }).getFrom('locations');
					return response.data.data || [];
				} catch (error) {
					return [];
				}
			};

			const fetchAreaSuggestions = async (query) => {
				if (!props.filter.district_code || query.trim().length < 2) {
					areaSuggestions.value = [];
					return;
				}

				try {
					const response = await colibriAPI().marketplace().params({ district_code: props.filter.district_code, upazila_code: props.filter.upazila_code, query: query.trim() }).getFrom('locations/areas');
					areaSuggestions.value = response.data.data || [];
				} catch (error) {
					areaSuggestions.value = [];
				}
			};

			const onAreaInput = () => {
				clearTimeout(areaSearchTimer);
				areaSearchTimer = setTimeout(async () => {
					await fetchAreaSuggestions(props.filter.area || '');
					emit('change');
				}, 350);
			};

			onMounted(async () => {
				countries.value = await fetchLocations('country');
				divisions.value = await fetchLocations('division');
				if (props.filter.division_code) {
					districts.value = await fetchLocations('district', props.filter.division_code);
				}
				if (props.filter.district_code) {
					upazilas.value = await fetchLocations('upazila', props.filter.district_code);
				}
				if (props.filter.district_code && props.filter.area) {
					await fetchAreaSuggestions(props.filter.area);
				}
			});

			return {
				countries,
				divisions,
				districts,
				upazilas,
				areaSuggestions,
				onAreaInput,
				selectCountry: (code) => {
					props.filter.country_code = code || null;
					props.filter.city = '';
					props.filter.division_code = null;
					props.filter.district_code = null;
					props.filter.upazila_code = null;
					props.filter.area = '';
					districts.value = [];
					upazilas.value = [];
					areaSuggestions.value = [];
					emit('change');
				},
				selectDivision: async (code) => {
					props.filter.country_code = 'BD';
					props.filter.division_code = code || null;
					props.filter.district_code = null;
					props.filter.upazila_code = null;
					props.filter.area = '';
					districts.value = code ? await fetchLocations('district', code) : [];
					upazilas.value = [];
					areaSuggestions.value = [];
					emit('change');
				},
				selectDistrict: async (code) => {
					props.filter.district_code = code || null;
					props.filter.upazila_code = null;
					props.filter.area = '';
					upazilas.value = code ? await fetchLocations('upazila', code) : [];
					areaSuggestions.value = [];
					emit('change');
				},
				selectUpazila: (code) => {
					props.filter.upazila_code = code || null;
					props.filter.area = '';
					areaSuggestions.value = [];
					emit('change');
				}
			};
		}
	});
</script>
