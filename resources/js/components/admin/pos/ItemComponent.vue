<template>
    <!--
      [POS-V5-DESIGN-CONVERGENCE 2026-05-02 R2] Tiles produits avec photo hero.
      - Photo aspect-ratio 4/3 si `item.thumb` existe, sinon fallback emoji 🍴
      - Body sous photo : nom (clamp 2 lignes) + prix rouge brand + bouton "+" rond
      - Hover : lift + scale image + bouton "+" devient rouge brand plein
      - Disponibilité : overlay rouge translucide centré "Indisponible"
      - Grille auto-fill responsive (s'adapte selon largeur cart panel/sidebar)
    -->
    <div ref="itemsGrid" class="pos-v5-grid grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-3 mb-8 md:mb-0">
        <!-- [iter15-mega-fix D-010 round-7 2026-05-10] aria-label must reflect tile state: when disabled (rupture), 'Ajouter' is misleading -->
        <button v-for="item in items" :key="item.id || item"
            type="button"
            :class="['pos-v5-tile', tileClassList(item)]"
            :aria-disabled="isCatalogTileUnavailable(item) ? 'true' : 'false'"
            :disabled="isCatalogTileUnavailable(item)"
            :aria-label="isCatalogTileUnavailable(item)
                ? $t('a11y.unavailable_item', { item: item.name })
                : $t('a11y.add_item', { item: item.name, price: itemOfferPrice(item) })"
            :data-pos-item-id="item.id"
            :aria-busy="pendingItemId != null && String(pendingItemId) === String(item.id) ? 'true' : 'false'"
            @keyup.enter.prevent="addItem(item)"
            @keyup.space.prevent="addItem(item)">
            <!-- Photo hero (aspect-ratio 4/3) -->
            <div class="pos-v5-tile__visual">
                <img loading="lazy" decoding="async" v-if="item.thumb"
                    :src="item.thumb"
                    :alt="item.name"
                    class="pos-v5-tile__image" />
                <span v-else class="pos-v5-tile__visual-fallback" aria-hidden="true">🍴</span>
                <span v-if="isCatalogTileUnavailable(item)" class="pos-item-86-badge pos-v5-tile__overlay">{{ $t('pos.item_86_d') }}</span>
            </div>
            <!-- Body -->
            <div class="pos-v5-tile__body">
                <h3 class="pos-v5-tile__name text-sm font-bold capitalize leading-snug line-clamp-2">{{ item.name }}</h3>
                <!-- [CAISSE-INGREDIENTS 2026-06-04] Ingrédients lisibles sur la tuile (sans clic) :
                     le caissier répond "qu'y a-t-il dedans ?" d'un coup d'œil. Texte muté, 2 lignes max. -->
                <p v-if="item.description" class="pos-v5-tile__desc" :title="item.description">{{ item.description }}</p>
                <div class="pos-v5-tile__foot">
                    <h4 class="pos-v5-tile__price">
                        {{ item.offer.length > 0 ? item.offer[0].currency_price : item.currency_price }}
                    </h4>
                    <span aria-hidden="true" class="pos-v5-tile__add">
                        <i class="lab lab-bag-2" style="font-size:13px;"></i>
                    </span>
                </div>
            </div>
        </button>
    </div>

    <!--========INFO PART START=========-->
    <div id="item-info-modal" ref="itemInfoModal" class="modal ff-modal info-modal">
        <div class="modal-dialog" v-if="itemInfo">
            <div class="modal-header flex items-start gap-3">
                <h3 class="modal-title text-base font-medium">{{ itemInfo.name }}</h3>
                <button type="button" class="modal-close fa-regular fa-circle-xmark" :aria-label="$t('button.close')" @click.prevent="infoModalHide"></button>
            </div>
            <div class="modal-body">
                {{ itemInfo.caution }}
            </div>
        </div>
    </div>
    <!--========INFO PART END===========-->

    <!--========VARIATION PART START=========
       [POS-V5-DESIGN-CONVERGENCE 2026-05-02] Refonte chrome modal + header V5.
       L'image item devient ronde 88px (mirror wizard composition chips).
       La logique du wizard reste FROZEN (utilisé pour produits sans wizard).
    -->
    <div id="item-variation-modal" ref="itemVariationModal" class="modal ff-modal pos-v4-item-wizard-modal pos-v5-item-modal" role="dialog" aria-modal="true" aria-labelledby="item-variation-modal-title" tabindex="-1" :data-pos-drinks-catalog="drinksCatalogJson">
        <div
            class="modal-dialog pos-v4-item-wizard-dialog max-w-[820px] w-full flex flex-col max-h-[min(100dvh,100vh)] overflow-hidden rounded-xl bg-white shadow-xl"
            v-if="item">
            <div class="modal-header items-start border-none pb-0 flex-shrink-0 pos-v5-item-modal__head">
                <div class="flex gap-4 items-center">
                    <img loading="lazy" decoding="async" class="flex-shrink-0 w-[88px] h-[88px] object-cover rounded-full ring-2 ring-[var(--pos-v5-brand-red-soft)] shadow-md" :src="item.thumb"
                        alt="thumbnail">
                    <div class="flex-auto">
                        <div class="flex items-start gap-2 mb-1">
                            <h3 id="item-variation-modal-title" class="text-base font-bold capitalize text-[var(--pos-v5-ink)]">{{ item.name }}</h3>
                            <button v-if="item.caution" type="button" class="info-btn mt-0.5 flex items-start"
                                data-modal="#item-info-modal" @click.prevent="infoModalShow(item.name, item.caution)">
                                <i class="lab lab-information font-fill-paragraph transition lab-font-size-16"></i>
                            </button>
                        </div>
                        <p class="text-xs mb-2 text-[var(--pos-v5-ink-soft)]">{{ item.description }}</p>
                        <h4 class="text-lg font-extrabold text-[var(--pos-v5-brand-red)] pos-v5-tabular">{{ item.offer.length > 0 ? item.offer[0].currency_price :
                            item.currency_price }}</h4>
                    </div>
                </div>
                <button type="button" class="modal-close lab-close-circle-line font-fill-danger lab-font-size-24"
                    :aria-label="$t('button.close')" @click.prevent="variationModalHide"></button>
            </div>
            <div class="modal-body pos-v4-item-wizard-scroll flex-1 min-h-0 overflow-y-auto overscroll-contain">
                <div class="flex items-center gap-2 mb-4">
                    <h3 class="text-sm leading-6 font-medium first-letter:uppercase text-heading">
                        {{ $t('label.quantity') }}:</h3>
                    <div class="flex items-center indec-group py-1 px-2 rounded-xl bg-[#F7F7FC]">
                        <button @click.prevent="quantityDecrement"
                            class="fa-solid fa-minus text-[10px] w-[18px] h-[18px] leading-4 text-center rounded-full border transition text-primary border-primary hover:bg-primary hover:text-white indec-minus"></button>
                        <input type="number" v-on:keypress="onlyNumber($event)" v-on:keyup="quantityUp"
                            v-model="temp.quantity"
                            class="text-center w-7 text-xs font-semibold text-heading indec-value">
                        <button @click.prevent="quantityIncrement"
                            class="fa-solid fa-plus text-[10px] w-[18px] h-[18px] leading4 text-center rounded-full border transition text-primary border-primary hover:bg-primary hover:text-white indec-plus"></button>
                    </div>
                </div>
                <div class="mb-4" v-if="item.itemAttributes.length > 0">
                    <div class="space-y-4">
                        <div v-for="itemAttribute in item.itemAttributes" :key="itemAttribute.id"
                            class="rounded-xl border border-[#EFF0F6] p-3 bg-white">
                            <div class="flex items-start justify-between gap-3 mb-2">
                                <div>
                                    <h3 class="text-sm leading-6 font-medium capitalize text-heading">
                                        {{ itemAttribute.name }}
                                    </h3>
                                    <p class="text-[11px] text-[#6E7191]">
                                        Min {{ getAttributeConfig(itemAttribute).minSelect }} / Max {{ getAttributeConfig(itemAttribute).maxSelect }}
                                    </p>
                                </div>
                                <span v-if="isMultiAttribute(itemAttribute)"
                                    :class="hasAttributeSelectionError(itemAttribute) ? 'bg-red-100 text-red-600' : 'bg-green-100 text-green-700'"
                                    class="inline-flex items-center rounded-full px-2.5 py-1 text-[11px] font-semibold">
                                    {{ getAttributeTotalQuantity(itemAttribute.id) }} / {{ getAttributeConfig(itemAttribute).maxSelect }}
                                </span>
                            </div>

                            <p v-if="hasAttributeSelectionError(itemAttribute)" class="mb-2 text-[11px] text-red-600">
                                {{ itemAttribute.name }}: minimum {{ getAttributeConfig(itemAttribute).minSelect }} requis.
                            </p>

                            <div class="space-y-2">
                                <template v-for="(variation, vIdx) in getAttributeVariations(itemAttribute)" :key="variation.id">
                                    <label v-if="!isMultiAttribute(itemAttribute)"
                                        :title="modifierUnavailableReason(variation)"
                                        :aria-disabled="isModifierUnavailable(variation) ? 'true' : 'false'"
                                        :class="getVariationQuantity(variation.id) > 0
                                            ? 'border-primary bg-[#FFE8DD] opt-choisie'
                                            : ['border', teinteOption(vIdx)]"
                                        class="w-full min-h-[72px] cursor-pointer py-3 px-3 gap-3 rounded-lg flex items-center border-2 transition opt-choix"
                                        :style="isModifierUnavailable(variation) ? 'opacity:.5;cursor:not-allowed;' : ''">
                                        <div class="custom-radio sm flex-shrink-0">
                                            <input :checked="getVariationQuantity(variation.id) > 0"
                                                :disabled="isModifierUnavailable(variation)"
                                                @change="selectLegacyVariation(itemAttribute, variation)"
                                                type="radio"
                                                :id="variation.item_attribute_id + '-' + variation.name"
                                                class="custom-radio-field">
                                            <span class="custom-radio-span"></span>
                                        </div>
                                        <img loading="lazy" decoding="async" v-if="variation.thumb" class="w-10 h-10 object-cover rounded flex-shrink-0" :src="variation.thumb" :alt="variation.name">
                                        <div class="flex-1 min-w-0">
                                            <h3 class="block capitalize text-sm font-semibold text-heading">
                                                {{ textShortener(variation.name, 18) }}</h3>
                                            <h4 v-if="variation.price > 0" class="block text-xs font-medium text-heading">
                                                +{{ variation.currency_price }}
                                            </h4>
                                            <span v-if="isModifierUnavailable(variation)" class="block text-[10px] font-semibold text-danger">
                                                {{ $t('pos.item_86_d') }}
                                            </span>
                                        </div>
                                    </label>

                                    <div v-else class="flex items-center gap-3 rounded-lg border border-[#F7F7FC] bg-[#F7F7FC] py-2 px-3"
                                        :title="modifierUnavailableReason(variation)"
                                        :style="isModifierUnavailable(variation) ? 'opacity:.5;' : ''">
                                        <img loading="lazy" decoding="async" v-if="variation.thumb" class="w-10 h-10 object-cover rounded flex-shrink-0" :src="variation.thumb" :alt="variation.name">
                                        <div class="flex-1 min-w-0">
                                            <h3 class="block capitalize text-xs text-heading">
                                                {{ textShortener(variation.name, 18) }}
                                            </h3>
                                            <h4 v-if="variation.price > 0" class="block text-xs font-medium text-heading">
                                                +{{ variation.currency_price }}
                                            </h4>
                                            <span v-if="isModifierUnavailable(variation)" class="block text-[10px] font-semibold text-danger">
                                                {{ $t('pos.item_86_d') }}
                                            </span>
                                        </div>
                                        <div class="flex items-center indec-group py-1 px-2 rounded-xl bg-white">
                                            <button @click.prevent="decrementVariation(itemAttribute, variation)"
                                                :disabled="getVariationQuantity(variation.id) === 0"
                                                class="fa-solid fa-minus text-[10px] w-[18px] h-[18px] leading-4 text-center rounded-full border transition text-primary border-primary hover:bg-primary hover:text-white indec-minus disabled:opacity-40 disabled:cursor-not-allowed"></button>
                                            <span class="text-center w-7 text-xs font-semibold text-heading">
                                                {{ getVariationQuantity(variation.id) }}
                                            </span>
                                            <button @click.prevent="incrementVariation(itemAttribute, variation)"
                                                :disabled="isAttributeAtMax(itemAttribute) || isModifierUnavailable(variation)"
                                                class="fa-solid fa-plus text-[10px] w-[18px] h-[18px] leading-4 text-center rounded-full border transition text-primary border-primary hover:bg-primary hover:text-white indec-plus disabled:opacity-40 disabled:cursor-not-allowed"></button>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>
                <!-- [WIZARD-VARIATION-BRIDGE 2026-06-24] Le shim FROZEN public/js/pos-wizard.js
                     (overlay « design parfait » de la caisse) transfère les choix viande/sauce/pain
                     vers le modal Vue en écrivant dans des <select> (viande l.4039, sauce l.3740,
                     pain l.3764). Or la v5 rend ces attributs single-select en radios SANS `value`
                     → le bridge value-based no-op → l'ordre soumettait les variations PAR DÉFAUT
                     (1ʳᵉ viande/sauce), faussant le composition_snapshot NF525 + le KDS, et perdant
                     la 2ᵉ viande (Tacos L/Méga/Terminator). Ces <select> cachés write-only sont des
                     CIBLES de bridge : le wrapper .form-group porte le nom d'attribut (filtre viande),
                     l'option.value = id de variation (sauce/pain par id ; viandes par index → la 2ᵉ
                     viande tombe dans le 2ᵉ select). @change → setVariationQuantity = SSOT de sélection.
                     Aucun fichier frozen modifié. -->
                <div aria-hidden="true" class="pos-wizard-variation-bridge"
                     style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0;"
                     v-if="item.itemAttributes.length > 0">
                    <div v-for="bridgeAttr in item.itemAttributes" :key="'vbridge-' + bridgeAttr.id"
                         class="form-group" :data-bridge-attr="bridgeAttr.id">
                        <span>{{ bridgeAttr.name }}</span>
                        <!-- [B-006] tabindex=-1 : conteneur aria-hidden → jamais focusable
                             clavier (disabled casserait le shim pos-wizard). -->
                        <select tabindex="-1" :data-bridge-select="bridgeAttr.id" @change="onWizardBridgeSelect(bridgeAttr, $event)">
                            <option value=""></option>
                            <option v-for="bridgeVar in getAttributeVariations(bridgeAttr)"
                                    :key="'vbo-' + bridgeVar.id" :value="bridgeVar.id">{{ bridgeVar.name }}</option>
                        </select>
                    </div>
                    <!-- Extras (crudités + suppléments) : le shim frozen toggle des
                         `.extra .custom-checkbox-field` (value=extra id). La v5 rend les
                         extras en boutons +/- → sans ces checkboxes le supplément +0,90 ne
                         se transférait pas → le backend re-facturait SANS (sous-facturation
                         NF525). @change → setExtraQuantity = SSOT extras. -->
                    <div v-for="bridgeExtra in item.extras" :key="'ebridge-' + bridgeExtra.id"
                         class="extra" :data-bridge-extra="bridgeExtra.id">
                        <label>{{ bridgeExtra.name }}</label>
                        <input type="checkbox" tabindex="-1" class="custom-checkbox-field" :value="bridgeExtra.id"
                               :checked="getExtraQuantity(bridgeExtra.id) > 0"
                               @change="onWizardBridgeExtra(bridgeExtra, $event)">
                    </div>
                </div>
                <div class="mb-4" v-if="item.extras.length > 0">
                    <h3 class="text-sm leading-6 font-medium capitalize mb-2 text-heading">{{ $t('label.extras') }}</h3>
                    <div class="space-y-2">
                        <div v-for="extra in item.extras" :key="extra.id"
                            class="flex items-center gap-3 rounded-lg border border-[#F7F7FC] bg-[#F7F7FC] py-2 px-3"
                            :title="modifierUnavailableReason(extra)"
                            :style="isModifierUnavailable(extra) ? 'opacity:.5;' : ''">
                            <img loading="lazy" decoding="async" v-if="extra.thumb" class="w-10 h-10 object-cover rounded flex-shrink-0" :src="extra.thumb" :alt="extra.name">
                            <div class="flex-1 min-w-0">
                                <h3 class="block capitalize mb-1 text-xs text-heading">
                                    {{ textShortener(extra.name, 18) }}</h3>
                                <h4 class="block text-xs font-medium text-heading">+{{ extra.currency_price }}</h4>
                                <span v-if="isModifierUnavailable(extra)" class="block text-[10px] font-semibold text-danger">
                                    {{ $t('pos.item_86_d') }}
                                </span>
                            </div>
                            <div class="flex items-center indec-group py-1 px-2 rounded-xl bg-white">
                                <button @click.prevent="decrementExtra(extra)"
                                    :disabled="getExtraQuantity(extra.id) === 0"
                                    class="fa-solid fa-minus text-[10px] w-[18px] h-[18px] leading-4 text-center rounded-full border transition text-primary border-primary hover:bg-primary hover:text-white indec-minus disabled:opacity-40 disabled:cursor-not-allowed"></button>
                                <span class="text-center w-7 text-xs font-semibold text-heading">
                                    {{ getExtraQuantity(extra.id) }}
                                </span>
                                <button @click.prevent="incrementExtra(extra)"
                                    :disabled="isModifierUnavailable(extra)"
                                    class="fa-solid fa-plus text-[10px] w-[18px] h-[18px] leading-4 text-center rounded-full border transition text-primary border-primary hover:bg-primary hover:text-white indec-plus"></button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="mb-5" v-if="item.addons.length > 0">
                    <h3 class="text-sm leading-6 font-medium capitalize mb-2 text-heading">{{ $t('label.addons') }}</h3>
                    <div class="swiper addon-swiper">
                        <Swiper :speed="280" slidesPerView="auto" :spaceBetween="16">
                            <SwiperSlide v-for="addon in item.addons" :key="addon">
                                <div class="!w-fit !relative">
                                    <div @click.prevent="changeAddon(addon)"
                                        :data-addon-id="addon.id"
                                        :data-addon-name="addon.addon_item_name"
                                        :data-addon-active="addons[addon.id] ? '1' : '0'"
                                        :title="modifierUnavailableReason(addon)"
                                        class="addon cursor-pointer w-fit min-w-[200px] h-[70px] rounded-lg flex border border-[#EFF0F6]"
                                        :style="isAddonUnavailable(addon) ? 'opacity:.5;cursor:not-allowed;' : ''">
                                        <img loading="lazy" decoding="async" class="w-[68px] h-full object-cover ltr:rounded-l-lg rtl:rounded-r-lg flex-shrink-0"
                                            :src="addon.thumb" alt="thumbnail">
                                        <div class="ltr:rounded-r-lg rtl:rounded-l-lg w-full py-1 px-2">
                                            <span
                                                class="block text-xs text-ellipsis whitespace-nowrap overflow-hidden w-fit max-w-[100px] capitalize text-heading">
                                                {{ addon.addon_item_name }}
                                            </span>
                                            <p v-if="addon.variation_names.length > 0"
                                                class=" text-left text-[10px] leading-4 capitalize mb-1.5 cursor-pointer">
                                                <span v-for="(variation, index) in addon.variation_names">
                                                    {{ textShortener(variation.name, 8) }}
                                                    <span v-if="index + 1 < addon.variation_names.length">,
                                                        &nbsp;</span>
                                                </span>
                                            </p>
                                            <span
                                                class="block text-xs font-semibold text-heading ltr:text-left rtl:text-right">
                                                {{ addon.total_currency_price }}
                                            </span>
                                            <span v-if="isAddonUnavailable(addon)" class="block text-[10px] font-semibold text-danger">
                                                {{ $t('pos.item_86_d') }}
                                            </span>
                                        </div>
                                    </div>
                                    <div
                                        class="flex flex-col items-end justify-between h-full absolute top-0 ltr:right-0 rtl:left-0 z-10 p-2">
                                        <button type="button" class="info-btn" data-modal="#item-info-modal"
                                            @click.prevent="infoModalShow(addon.addon_item_name, addon.caution)">
                                            <i
                                                class="lab lab-information font-fill-paragraph transition lab-font-size-16"></i>
                                        </button>

                                        <div class="flex items-center indec-group">
                                            <button @click.prevent="addonQuantityDecrement(addon.id)"
                                                class="fa-solid fa-minus text-[8px] w-4 h-4 leading-3 text-center rounded-full border transition text-primary border-primary hover:bg-primary hover:text-white indec-minus"></button>
                                            <input v-on:keypress="onlyNumber($event)"
                                                v-on:keyup="addonQuantityUp(addon.id)" v-model="addonQuantity[addon.id]"
                                                :disabled="isAddonUnavailable(addon)"
                                                type="number"
                                                class="text-center w-5 text-xs font-semibold text-heading indec-value">
                                            <button @click.prevent="addonQuantityIncrement(addon.id)"
                                                :disabled="isAddonUnavailable(addon)"
                                                class="fa-solid fa-plus text-[8px] w-4 h-4 leading-3 text-center rounded-full border transition text-primary border-primary hover:bg-primary hover:text-white indec-plus"></button>
                                        </div>
                                    </div>
                                </div>
                            </SwiperSlide>
                        </Swiper>
                    </div>
                </div>

                <div class="mb-6">
                    <h3 class="text-xs leading-6 font-medium capitalize mb-2 text-heading">
                        {{ $t('label.special_instructions') }}
                    </h3>
                    <textarea v-model="temp.instruction" :placeholder="$t('message.add_note')"
                        class="h-12 w-full rounded-lg border py-1.5 px-2 placeholder:text-[10px] placeholder:text-[#6E7191] border-[#D9DBE9]"></textarea>
                    <small class="db-field-alert" v-if="instructionError">{{ instructionError }}</small>
                </div>
            </div>
            <div
                class="pos-v4-item-wizard-footer pos-add-to-cart-sticky pos-v5-item-modal__foot flex-shrink-0 border-t border-[var(--pos-v5-border)] bg-white px-4 pb-4 pt-3"
                data-wiz-vue-footer
            >
                    <button type="button" :disabled="!canAddToCart" @click.prevent="addToCart"
                        class="pos-v5-item-add-cta flex items-center justify-center gap-3 rounded-2xl text-base py-3 px-4 font-extrabold w-full text-white disabled:opacity-50 disabled:cursor-not-allowed transition">
                        <i class="icon-bag-2" aria-hidden="true"></i>
                        <span>
                            {{ $t('button.add_to_cart') }} ·
                            <span class="pos-v5-tabular">{{
                                currencyFormat(temp.total_price, setting.site_digit_after_decimal_point,
                                    setting.site_default_currency_symbol, setting.site_currency_position)
                            }}</span>
                        </span>
                    </button>
                    <div v-if="itemUnavailabilityBannerVisible" class="alert alert-warning mt-2" role="status">
                        {{ $t('pos.item_unavailable_during_edit') }}
                    </div>
            </div>
        </div>
    </div>
    <!--========VARIATION PART END===========-->

    <!--========TILE LOADING (feedback instantané) START=========
       [PERF 2026-07-23 POS-instant-open] Réaction visuelle < 16 ms au clic tuile :
       overlay « Chargement… » affiché AVANT le retour réseau de item/details, puis
       remplacé par le wizard dès que la donnée arrive (ou fermé proprement en cas d'échec).
       Élément SÉPARÉ de #item-variation-modal : la classe .active du modal reste posée
       UNIQUEMENT au succès → contrat du shim frozen pos-wizard.js strictement inchangé.
    -->
    <div v-if="wizardLoading" class="pos-tile-loading-overlay" role="status" aria-live="polite"
        aria-busy="true" data-testid="pos-tile-loading">
        <div class="pos-tile-loading-card">
            <span class="pos-tile-loading-spinner" aria-hidden="true"></span>
            <span class="pos-tile-loading-label">{{ $t('label.loading') }}</span>
        </div>
    </div>
    <!--========TILE LOADING END===========-->
</template>

<script>
import appService from "../../../services/appService";
import _ from "lodash";
import alertService from "../../../services/alertService";
import { Swiper, SwiperSlide } from 'swiper/vue';
import 'swiper/css';
import {
    normalizeExtraEntries,
    normalizeId,
    normalizeQuantity,
    normalizeVariationEntries,
} from "../../../helpers/posNormalizeIds";
import { extractCashierNote } from "../../../helpers/posWizardInstruction";
// [P0-01 2026-09-30] Id sous lequel l'assistant de caisse AFFICHE une viande (les ids
// diffèrent par attribut pour un même nom ; le wizard dédoublonne par nom). Voir l'en-tête
// du helper pour la mesure et la cause racine.
import { idViandeCanonique } from "../../../helpers/posViandeCanonique";
import {
    extraFritesSauceQuantity,
    findSauceSupplementExtra,
    formulaOptionExtras,
} from "../../../helpers/posFormulaBilling";
// [T-CAISSE-1TAP 2026-08-19 · GOAL owner] Un produit sans aucune option n'a rien
// à demander : il rejoint le panier en un seul appui. Voir helpers/posQuickAdd.js.
import { itemHasNoChoices } from "../../../helpers/posQuickAdd";

function createEmptyTemp() {
    return {
        name: "",
        image: "",
        item_id: 0,
        quantity: 0,
        discount: 0,
        currency_price: 0,
        convert_price: 0,
        item_variations: [],
        item_extras: [],
        item_variation_total: 0,
        item_extra_total: 0,
        total_price: 0,
        instruction: "",
    };
}

export default {
    name: "itemComponent",
    components: {
        Swiper,
        SwiperSlide,
    },
    props: {
        items: Object,
        drinksCatalog: {
            type: Array,
            default: function () { return []; }
        }
    },
    // [POS-CATEGORY-FIRST 2026-06-23 /goal] Emitted after a NEW cart line is
    // added (simple item or Vanilla-wizard add) so PosComponent can auto-return
    // to the category grid hub. Edits (replaceCartLine) do NOT emit.
    emits: ['item:added'],
    data() {
        return {
            item: null,
            itemInfo: null,
            // [PERF 2026-07-23 POS-instant-open] Feedback instantané au clic tuile :
            // `wizardLoading` pilote l'overlay « Chargement… » (rendu AVANT le retour
            // réseau de item/details) ; `pendingItemId` marque la tuile pressée (aria-busy
            // + état visuel). Aucun impact sur la classe .active du modal (contrat frozen).
            wizardLoading: false,
            pendingItemId: null,
            addons: {},
            addonQuantity: {},
            itemArrays: [],
            /** Index ligne panier en cours d’édition (null = ajout normal) */
            editingCartIndex: null,
            // [VG-2026-10-21 C4] « Dupliquer » : l'ajout crée une SECONDE ligne, jamais fusionnée à l'original.
            addAsNewCartLine: false,
            /** True juste après ouverture depuis le panier : garde convert_price enregistré (wizard) jusqu’à une modif */
            usePricedCartBase: false,
            settings: {
                itemsToShow: 4.3,
                wrapAround: false,
                snapAlign: "start"
            },
            addonSettings: {
                itemsToShow: 3,
                wrapAround: false,
                snapAlign: "start"
            },
            temp: createEmptyTemp(),
            instructionError: ""
        }
    },
    computed: {
        setting: function () {
            return this.$store.getters['frontendSetting/lists'];
        },
        /**
         * Live catalogue flag from ItemAvailabilityChanged / API.
         * Absent legacy items are treated as available (backward compat).
         */
        catalogItemAvailable: function () {
            if (!this.item) return true;
            const v = this.item.is_available;
            if (v === undefined || v === null) return true;
            return v === true || v === 1 || v === '1';
        },
        itemUnavailabilityBannerVisible: function () {
            return Boolean(this.item) && !this.catalogItemAvailable;
        },
        canAddToCart: function () {
            const modal = this.$refs?.itemVariationModal;
            const wizardBridged = parseFloat(modal?.dataset?.wizardTotal || 0) || 0;
            // Single-page pos-wizard submits via dataset + instruction; legacy <select> sync often
            // does not run on POS V5 (no viande dropdowns), so Vue temp.item_variations can lag while
            // the wizard state is authoritative — do not block on hasSelectionErrors in that case.
            if (wizardBridged > 0) {
                return this.catalogItemAvailable;
            }
            return this.temp.total_price > 0 && !this.hasSelectionErrors() && this.catalogItemAvailable;
        },
        /**
         * [POS-WIZARD-DRINKS 2026-05-02] Sérialisation du catalogue boissons pour le shim
         * `public/js/pos-wizard.js` (vanilla JS hors webpack). Le wizard lit cet attribut
         * DOM pour détecter quels addons du produit sont des boissons (cross-reference
         * id catalogue / nom catalogue), assurant la symétrie POS↔borne.
         */
        drinksCatalogJson: function () {
            try {
                return JSON.stringify(Array.isArray(this.drinksCatalog) ? this.drinksCatalog : []);
            } catch (e) {
                return '[]';
            }
        },
    },
    methods: {
        /**
         * [PROPRIETAIRE 2026-08-28] UNE TEINTE STABLE PAR CHOIX.
         *
         * Sa demande : « les choix, on a dit de lui mettre plus grand pour occuper tout
         * l'espace quand y en a, ainsi que mettre des couleurs, comme ca c'est plus facile
         * a choisir pour le caissier ».
         *
         * Les options etaient toutes du meme gris tres pale (#F7F7FC) : rien ne les
         * distinguait sinon un nom a relire a chaque commande, en 12 px. Les crudites de
         * l'assistant, elles, sont deja colorees — c'est ce modele que le proprietaire
         * voulait etendre.
         *
         * La teinte suit la POSITION, pas le nom : elle reste donc identique tant que la
         * carte ne bouge pas, et la memoire du geste s'installe — « l'algerienne, c'est
         * l'orange, deuxieme ligne ». Huit teintes qui tournent, assez pales pour qu'un
         * texte sombre reste lisible dessus.
         *
         * Le choix RETENU garde son fond orange de marque : il doit rester le signal le
         * plus fort de l'ecran, quelle que soit la teinte de repos de la pastille.
         */
        teinteOption(index) {
            const TEINTES = [
                'opt-t1', 'opt-t2', 'opt-t3', 'opt-t4',
                'opt-t5', 'opt-t6', 'opt-t7', 'opt-t8',
            ];

            return TEINTES[Number(index) % TEINTES.length];
        },

        onlyNumber: function (e) {
            return appService.onlyNumber(e);
        },
        textShortener: function (text, number) {
            return appService.textShortener(text, number);
        },
        currencyFormat: function (amount, decimal, currency, position) {
            return appService.currencyFormat(amount, decimal, currency, position);
        },
        resetTempState: function () {
            this.temp = createEmptyTemp();
            this.addons = {};
            this.addonQuantity = {};
        },
        normalizeLoadedItem: function (raw) {
            const item = Object.assign({}, raw || {});
            item.offer = Array.isArray(item.offer) ? item.offer : [];
            item.addons = Array.isArray(item.addons) ? item.addons : [];
            item.extras = Array.isArray(item.extras) ? item.extras : [];
            item.itemAttributes = Array.isArray(item.itemAttributes) ? item.itemAttributes : [];
            item.variations = item.variations && typeof item.variations === 'object' ? item.variations : {};
            return item;
        },
        showItemLoadError: function (error) {
            if (typeof console !== 'undefined' && console.error) {
                console.error('[POS] item/details failed', error);
            }
            alertService.error(this.$t('message.something_went_wrong') || 'Erreur lors du chargement du produit.');
        },
        renderedItemsList: function () {
            if (Array.isArray(this.items)) {
                return this.items;
            }
            if (this.items && typeof this.items === 'object') {
                return Object.values(this.items);
            }
            return [];
        },
        findRenderedItemById: function (itemId) {
            const normalizedItemId = normalizeId(itemId);
            if (normalizedItemId === null) {
                return null;
            }

            return this.renderedItemsList()
                .find((row) => normalizeId(row && row.id) === normalizedItemId) || null;
        },
        handleNativeTileClick: function (event) {
            if (event?.__fkPosTileHandled) {
                return;
            }

            const tile = event?.target?.closest?.('[data-pos-item-id]');
            if (!tile) {
                return;
            }
            if (tile.disabled || tile.getAttribute('aria-disabled') === 'true') {
                return;
            }

            const selectedItem = this.findRenderedItemById(tile.getAttribute('data-pos-item-id'));
            if (!selectedItem || this.isCatalogTileUnavailable(selectedItem)) {
                return;
            }

            event.__fkPosTileHandled = true;
            event.preventDefault();
            this.variationModalShow(selectedItem);
        },
        // [PERF 2026-07-23 POS-instant-open] Préchauffe item/details AVANT le clic (au survol
        // `pointerover` / à l'appui `pointerdown`) : la donnée est prête au relâchement, le
        // wizard s'ouvre quasi-instantanément. La dédup réseau (in-flight + TTL) est assurée
        // par le cache store, donc pointer + clic ne déclenchent qu'UNE requête.
        handleTilePrewarm: function (event) {
            const tile = event?.target?.closest?.('[data-pos-item-id]');
            if (!tile) {
                return;
            }
            if (tile.disabled || tile.getAttribute('aria-disabled') === 'true') {
                return;
            }
            const selectedItem = this.findRenderedItemById(tile.getAttribute('data-pos-item-id'));
            if (!selectedItem || this.isCatalogTileUnavailable(selectedItem)) {
                return;
            }
            this.prewarmItemDetails(selectedItem.id);
        },
        prewarmItemDetails: function (itemId) {
            if (itemId === null || itemId === undefined) {
                return;
            }
            // Best-effort : on avale les erreurs (le vrai clic re-tentera et surfacera l'erreur).
            try {
                const pending = this.$store.dispatch('item/details', this.posItemDetailsPayload(itemId));
                if (pending && typeof pending.catch === 'function') {
                    pending.catch(() => {});
                }
            } catch (e) { /* ignore */ }
        },
        posItemDetailsPayload: function (id) {
            const payload = { id, surface: 'pos' };
            const branchId = this.$store.getters['auth/authBranchId']
                || this.$store.getters.authBranchId
                || this.$store.state?.auth?.authBranchId
                || null;
            if (branchId) {
                payload.branch_id = branchId;
            }
            return payload;
        },
        getAttributeConfig: function (attribute) {
            const maxSelect = normalizeQuantity(attribute && attribute.max_select, 1);
            const allowRepeat = Boolean(attribute && attribute.allow_repeat);
            const isMulti = maxSelect > 1 || allowRepeat;
            // [Root cause 2026-09-23, test-e2e caisse dupliquer/modifier] `normalizeId` est
            // conçu pour des clés étrangères (jamais légitimement 0) et traite TOUT 0 comme
            // absent (`normalized <= 0` -> null). `min_select=0` est pourtant une valeur
            // valide et courante ("optionnel, aucun minimum") — ex. "Viande 2"/"Viande 3"
            // (créneaux de viande additionnelle). Réutiliser `normalizeId` ici convertissait
            // silencieusement min_select=0 en `null`, qui retombait ensuite sur le défaut
            // `(isMulti ? 0 : 1)` = 1 pour un attribut à choix unique — un attribut réellement
            // optionnel était donc TOUJOURS traité comme requis, peu importe sa vraie valeur.
            const rawMinSelect = attribute ? attribute.min_select : null;
            const minSelectRaw = (rawMinSelect === null || rawMinSelect === undefined || rawMinSelect === '')
                ? null
                : Math.max(0, Math.floor(Number(rawMinSelect)));
            const minSelect = (minSelectRaw === null || !Number.isFinite(minSelectRaw))
                ? (isMulti ? 0 : 1)
                : Math.min(minSelectRaw, maxSelect);

            return {
                minSelect,
                maxSelect,
                allowRepeat,
                isMulti,
            };
        },
        isMultiAttribute: function (attribute) {
            return this.getAttributeConfig(attribute).isMulti;
        },
        getAttributeVariations: function (attribute) {
            if (!this.item || !attribute) return [];
            return Array.isArray(this.item.variations && this.item.variations[attribute.id])
                ? this.item.variations[attribute.id]
                : [];
        },
        findVariationById: function (variationId) {
            if (!this.item || !this.item.variations) return null;
            const normalizedVariationId = normalizeId(variationId);
            if (normalizedVariationId === null) return null;
            return Object.values(this.item.variations)
                .flatMap((rows) => Array.isArray(rows) ? rows : [])
                .find((variation) => normalizeId(variation && variation.id) === normalizedVariationId) || null;
        },
        findExtraById: function (extraId) {
            if (!this.item || !Array.isArray(this.item.extras)) return null;
            const normalizedExtraId = normalizeId(extraId);
            if (normalizedExtraId === null) return null;
            return this.item.extras.find((extra) => normalizeId(extra && extra.id) === normalizedExtraId) || null;
        },
        isModifierUnavailable: function (modifier) {
            if (!modifier) return false;
            const availability = modifier.is_available;
            if (availability === false || availability === 0 || availability === '0') {
                return true;
            }
            const status = Number(modifier.status);
            return status === 0 || status === 2 || status === 10;
        },
        isAddonUnavailable: function (addon) {
            return this.isModifierUnavailable(addon);
        },
        getAddonById: function (id) {
            if (!this.item || !Array.isArray(this.item.addons)) return null;
            const normalizedId = normalizeId(id);
            if (normalizedId === null) return null;
            return this.item.addons.find((addon) => normalizeId(addon && addon.id) === normalizedId) || null;
        },
        modifierUnavailableReason: function (modifier) {
            return modifier && modifier.unavailable_reason ? modifier.unavailable_reason : '';
        },
        pruneUnavailableRestoredSelections: function () {
            this.temp.item_variations = normalizeVariationEntries(this.temp.item_variations)
                .filter((entry) => {
                    const variation = this.findVariationById(entry.id);
                    return variation && !this.isModifierUnavailable(variation);
                });
            this.temp.item_extras = normalizeExtraEntries(this.temp.item_extras)
                .filter((entry) => {
                    const extra = this.findExtraById(entry.id);
                    return extra && !this.isModifierUnavailable(extra);
                });
            Object.keys(this.addons || {}).forEach((addonId) => {
                const addon = this.getAddonById(addonId);
                if (!addon || this.isAddonUnavailable(addon)) {
                    delete this.addons[addonId];
                    this.addonQuantity[addonId] = 1;
                }
            });
        },
        getVariationEntriesByAttribute: function (attributeId) {
            const normalizedAttributeId = normalizeId(attributeId);
            return normalizeVariationEntries(this.temp.item_variations)
                .filter((entry) => entry.item_attribute_id === normalizedAttributeId);
        },
        getVariationQuantity: function (variationId) {
            const normalizedVariationId = normalizeId(variationId);
            if (normalizedVariationId === null) return 0;

            const existing = normalizeVariationEntries(this.temp.item_variations)
                .find((entry) => entry.id === normalizedVariationId);

            return existing ? normalizeQuantity(existing.quantity, 1) : 0;
        },
        getAttributeTotalQuantity: function (attributeId) {
            return this.getVariationEntriesByAttribute(attributeId)
                .reduce((total, entry) => total + normalizeQuantity(entry.quantity, 1), 0);
        },
        isAttributeAtMax: function (attribute) {
            const config = this.getAttributeConfig(attribute);
            return this.getAttributeTotalQuantity(attribute.id) >= config.maxSelect;
        },
        hasAttributeSelectionError: function (attribute) {
            const config = this.getAttributeConfig(attribute);
            return this.getAttributeTotalQuantity(attribute.id) < config.minSelect;
        },
        hasSelectionErrors: function () {
            if (!this.item || !Array.isArray(this.item.itemAttributes)) return false;
            return this.item.itemAttributes.some((attribute) => this.hasAttributeSelectionError(attribute));
        },
        setVariationQuantity: function (attribute, variation, quantity) {
            this.bumpPricingToCatalog();
            const attributeId = normalizeId(attribute && attribute.id);
            const variationId = normalizeId(variation && variation.id);

            if (attributeId === null || variationId === null) return;
            if (this.isModifierUnavailable(variation) && quantity > this.getVariationQuantity(variationId)) return;

            const config = this.getAttributeConfig(attribute);
            const safeQuantity = Math.max(0, Math.floor(Number(quantity) || 0));
            let next = normalizeVariationEntries(this.temp.item_variations)
                .filter((entry) => entry.item_attribute_id !== attributeId || entry.id !== variationId);

            if (!config.isMulti) {
                next = next.filter((entry) => entry.item_attribute_id !== attributeId);
            }

            if (safeQuantity > 0) {
                next.push({
                    id: variationId,
                    item_attribute_id: attributeId,
                    quantity: safeQuantity,
                    variation_name: attribute.name,
                    name: variation.name,
                });
            }

            this.temp.item_variations = next;
            this.totalPriceSetup();
        },
        selectLegacyVariation: function (attribute, variation) {
            this.setVariationQuantity(attribute, variation, 1);
        },
        // [WIZARD-VARIATION-BRIDGE 2026-06-24] @change des <select> cachés pilotés par
        // le shim frozen pos-wizard.js. Mappe la variation choisie (par id) vers
        // temp.item_variations via le SSOT de sélection setVariationQuantity, pour que
        // l'ordre soumette la vraie viande/sauce/pain (et non le défaut). Single-select :
        // setVariationQuantity remplace déjà la variation de l'attribut.
        onWizardBridgeSelect: function (attribute, event) {
            const variationId = normalizeId(event && event.target ? event.target.value : null);
            if (variationId === null) return;
            const variation = (this.getAttributeVariations(attribute) || [])
                .find((entry) => normalizeId(entry && entry.id) === variationId);
            if (variation) {
                this.setVariationQuantity(attribute, variation, 1);
            }
        },
        // [WIZARD-VARIATION-BRIDGE 2026-06-24] @change des checkboxes cachées extras
        // pilotées par le shim frozen pos-wizard.js (cb.click() toggle). Reflète l'état
        // coché dans temp.item_extras via setExtraQuantity (SSOT) -> suppléments facturés.
        onWizardBridgeExtra: function (extra, event) {
            const checked = !!(event && event.target && event.target.checked);
            // [VIANDE-SUPPL-CHARGE 2026-07-01 — LOCK_POS_WIZARD_VIANDE_SUPPL_CHARGE_2026-07-01.md]
            // pos-wizard.js peut poser data-wizard-qty sur la checkbox de l'extra
            // « Viande supplémentaire » (N viandes en plus × 2,50€). Sinon binaire (1)
            // — comportement inchangé pour Cheddar & co.
            let quantity = checked ? 1 : 0;
            if (checked && event.target && typeof event.target.getAttribute === 'function') {
                const q = parseInt(event.target.getAttribute('data-wizard-qty'), 10);
                if (Number.isFinite(q) && q > 0) quantity = q;
            }
            this.setExtraQuantity(extra, quantity);
        },
        incrementVariation: function (attribute, variation) {
            if (this.isAttributeAtMax(attribute)) return;
            this.setVariationQuantity(attribute, variation, this.getVariationQuantity(variation.id) + 1);
        },
        decrementVariation: function (attribute, variation) {
            this.setVariationQuantity(attribute, variation, this.getVariationQuantity(variation.id) - 1);
        },
        getExtraQuantity: function (extraId) {
            const normalizedExtraId = normalizeId(extraId);
            if (normalizedExtraId === null) return 0;

            const existing = normalizeExtraEntries(this.temp.item_extras)
                .find((entry) => entry.id === normalizedExtraId);

            return existing ? normalizeQuantity(existing.quantity, 1) : 0;
        },
        setExtraQuantity: function (extra, quantity) {
            this.bumpPricingToCatalog();
            const extraId = normalizeId(extra && extra.id);

            if (extraId === null) return;
            if (this.isModifierUnavailable(extra) && quantity > this.getExtraQuantity(extraId)) return;

            const safeQuantity = Math.max(0, Math.floor(Number(quantity) || 0));
            const next = normalizeExtraEntries(this.temp.item_extras)
                .filter((entry) => entry.id !== extraId);

            if (safeQuantity > 0) {
                next.push({
                    id: extraId,
                    quantity: safeQuantity,
                    name: extra.name,
                    // [GOAL #5 2026-10-02] Prix catalogue, pour l'AFFICHAGE du panier et pour savoir si
                    // le bouton « Offert » s'applique. Jamais envoyé au backend (qui refacture lui-même).
                    unit_price: parseFloat(extra.convert_price) || 0,
                });
            }

            this.temp.item_extras = next;
            this.totalPriceSetup();
        },
        incrementExtra: function (extra) {
            this.setExtraQuantity(extra, this.getExtraQuantity(extra.id) + 1);
        },
        decrementExtra: function (extra) {
            this.setExtraQuantity(extra, this.getExtraQuantity(extra.id) - 1);
        },
        // [VG-2026-10-21 M3-001] Même prédicat que le wizard gelé (pos-wizard.js : attributs
        // « viande »/« meat »/« proteine ») : ce sont EXACTEMENT les <select> de pont qu'il remplit.
        isViandeAttribute: function (attribute) {
            const n = String((attribute && attribute.name) || '')
                .normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
            return n.includes('viande') || n.includes('meat') || n.includes('proteine');
        },
        // [VG-2026-10-21 M3-001] L'entrée occupe-t-elle un emplacement viande À CHOIX UNIQUE — ceux
        // que le wizard gelé réécrit par ses <select> de pont ? Résolue par l'attribut de la variation
        // au catalogue (repli : l'attribut porté par l'entrée). Les attributs viande multi-quantité
        // (allow_repeat) ne passent pas par ce pont : ils restent restaurés tels quels.
        isBridgedViandeEntry: function (entry) {
            const attributes = (this.item && Array.isArray(this.item.itemAttributes)) ? this.item.itemAttributes : [];
            const variation = this.findVariationById(entry && entry.id);
            const attributeId = normalizeId(variation ? variation.item_attribute_id : (entry && entry.item_attribute_id));
            const attribute = attributes.find((a) => normalizeId(a && a.id) === attributeId);
            return attribute ? (this.isViandeAttribute(attribute) && !this.getAttributeConfig(attribute).isMulti) : false;
        },
        initializeDefaultSelections: function () {
            if (!this.item || !Array.isArray(this.item.itemAttributes)) return;

            _.forEach(this.item.itemAttributes, (attribute) => {
                // [VG-2026-10-21 M3-001] JAMAIS de viande par défaut. Le wizard caisse (gelé) n'écrit
                // que les viandes CHOISIES, dans l'ordre, et n'efface jamais un emplacement : tout
                // défaut posé ici partait donc tel quel en cuisine et dans composition_snapshot.
                // Repro base locale (commandes 8023/8056) : « Viande 3 » passée à min_select=1 le
                // 29/09 → chaque Tacos M/L/XL scellait un « Cordon Bleu » jamais commandé. La
                // viande obligatoire reste exigée par le serveur (profil publié, MultiVariationConstraint)
                // et par le formulaire de repli (hasSelectionErrors) : un oubli est refusé, jamais comblé.
                if (this.isViandeAttribute(attribute)) return;

                const config = this.getAttributeConfig(attribute);
                const variations = this.getAttributeVariations(attribute);

                const firstAvailable = variations.find((variation) => !this.isModifierUnavailable(variation));

                // [Root cause 2026-09-23, test-e2e caisse dupliquer/modifier] Ce garde ne
                // vérifiait QUE `!config.isMulti` — tout attribut à choix unique (max_select<=1)
                // recevait un défaut, MÊME quand min_select=0 (optionnel). Repro réelle : un
                // Tacos M avec "Viande 2"/"Viande 3" (créneaux de viande additionnelle
                // optionnels, min_select=0) se voyait pré-remplir "Poulet mariné"/"Cordon Bleu"
                // — jamais choisis par le client — AVANT même le premier clic. Ça finissait
                // dans composition_snapshot (immuable) et sur le ticket cuisine : 3 viandes
                // facturées 0€ mais réellement PRÉPARÉES en trop. Un attribut optionnel doit
                // rester VIDE tant que le client ne l'a pas choisi — seul un attribut réellement
                // requis (min_select > 0) justifie un défaut pré-rempli.
                if (!config.isMulti && config.minSelect > 0 && firstAvailable) {
                    this.setVariationQuantity(attribute, firstAvailable, 1);
                }
            });
        },
        isCatalogTileUnavailable: function (row) {
            if (!row) return false;
            const v = row.is_available;
            if (v === undefined || v === null) return false;
            return v === false || v === 0 || v === '0';
        },
        tileClassList: function (row) {
            // [POS-V5 R2] Layout délégué à .pos-v5-tile (CSS scoped). Cette méthode
            // garde uniquement les flags d'état pour la compat sentinels.
            return {
                'pos-item-tile': true,
                'is-unavailable': this.isCatalogTileUnavailable(row),
                // [PERF 2026-07-23] État « pressé/chargement » de la tuile cliquée.
                'is-pending': this.pendingItemId != null && row != null
                    && String(this.pendingItemId) === String(row.id),
            };
        },
        onProductTileClick: function (selectedItem) {
            if (this.isCatalogTileUnavailable(selectedItem)) return;
            this.variationModalShow(selectedItem);
        },
        itemOfferPrice: function (row) {
            if (!row) return '';
            return row.offer && row.offer.length > 0 ? row.offer[0].currency_price : row.currency_price;
        },
        addItem: function (item) {
            this.onProductTileClick(item);
        },
        /**
         * [T11 POS_AVAILABILITY_LIVE_GUARD] Sync modal item when parent updates list from Echo.
         */
        syncItemAvailabilityFromBroadcast: function (itemId, isAvailable, reason) {
            // [PERF 2026-07-23 POS-instant-open] La dispo de cet item a changé → purge son
            // entrée du cache details POS pour que la prochaine ouverture reflète l'état
            // réel (sinon la fraîcheur est bornée par le TTL 60 s). Best-effort.
            try {
                this.$store.dispatch('item/invalidateDetails', itemId);
            } catch (e) { /* ignore */ }
            if (!this.item) return;
            if (parseInt(this.item.id, 10) !== parseInt(itemId, 10)) return;
            this.item = Object.assign({}, this.item, {
                is_available: isAvailable,
                availability_reason: reason != null ? reason : this.item.availability_reason,
            });
        },
        infoModalShow: function (name, caution) {
            this.itemInfo = {
                name: name,
                caution: caution
            };
            const modalTarget = this.$refs.itemInfoModal;
            modalTarget?.classList?.add("active");
            document.body.style.overflowY = "hidden";
        },
        infoModalHide: function () {
            this.itemInfo = null;
            const modalDiv = this.$refs.itemInfoModal;
            modalDiv?.classList?.remove("active");
            document.body.style.overflowY = "auto";
        },
        variationModalShow: function (selectedItem) {
            this.editingCartIndex = null;
            this.addAsNewCartLine = false; // [VG-2026-10-21 C4] un ajout depuis la grille fusionne, comme avant

            this.usePricedCartBase = false;
            this.resetTempState();

            // [PERF 2026-07-23 POS-instant-open] Feedback visuel IMMÉDIAT (< 16 ms), AVANT
            // l'aller-retour réseau : tuile pressée (aria-busy) + overlay « Chargement… ».
            // La classe .active du modal reste posée UNIQUEMENT au succès (plus bas) → le
            // shim frozen pos-wizard.js voit exactement la même séquence qu'aujourd'hui.
            this.pendingItemId = selectedItem ? selectedItem.id : null;
            this.wizardLoading = true;

            // [AUDIT 2026-04-17 R2] Surface=pos so the backend only returns
            // extras/variations visible on the cashier channel (NormalItemResource).
            this.$store.dispatch('item/details', this.posItemDetailsPayload(selectedItem.id))
                .then((res) => {

                    // [RED-TEAM 2026-08-19] On garde la charge BRUTE de côté : la garde
                    // d'ajout en un appui doit la lire ELLE, pas la version normalisée.
                    // `normalizeLoadedItem` remplace tout champ absent/null/mal typé par
                    // `[]` — un `item/details` dégradé (régression d'API, projection
                    // `surface=pos` fautive) ressemblerait donc à « produit sans option »
                    // et partirait au panier SANS viande, sans pain, sans sauce, en un
                    // appui et sans écran. C'est exactement le mode de panne du P0 borne
                    // du 2026-08-08, mais sur une réponse HTTP en succès.
                    const brut = res.data?.data;
                    const item = this.normalizeLoadedItem(brut);
                    this.item = item;

                    if (this.item.addons.length > 0) {
                        _.forEach(this.item.addons, (addon) => {
                            this.addonQuantity[addon.id] = 1;
                        });
                    }

                    this.temp.name = this.item.name;
                    this.temp.image = this.item.thumb;
                    this.temp.item_id = this.item.id;
                    this.temp.quantity = 1;
                    this.temp.discount = 0;
                    this.temp.convert_price = item.offer.length > 0 ? item.offer[0].convert_price : item.convert_price;
                    this.temp.currency_price = item.offer.length > 0 ? item.offer[0].currency_price : item.currency_price;
                    this.initializeDefaultSelections();
                    this.totalPriceSetup();

                    // [T-CAISSE-1TAP 2026-08-19 · GOAL owner] Produit SANS aucune
                    // option (boisson, dessert, accompagnement simple) : il partait
                    // quand même dans une modale plein écran ne contenant qu'un
                    // champ « Instruction spéciale » vide, et exigeait un SECOND
                    // clic pour rejoindre le panier. Deux fois le travail, et une
                    // modale bloquante, pour chaque canette — en plein coup de feu.
                    // Il rejoint désormais le panier directement.
                    // Le caissier garde l'accès à la consigne : le crayon ✎ de la
                    // ligne panier rouvre le wizard sur ce produit.
                    // `itemHasNoChoices` retombe sur l'ouverture du wizard à la
                    // moindre forme inattendue — un clic de trop est sans
                    // conséquence, un produit envoyé sans ses choix ne l'est pas.
                    //
                    // [RED-TEAM 2026-08-19] `canAddToCart` est OBLIGATOIRE dans cette
                    // condition. Sans lui, un produit devenu INDISPONIBLE ou en
                    // RUPTURE depuis le dernier rafraîchissement de la grille (la
                    // tuile dit encore « dispo », le détail frais dit « non ») donnait
                    // un clic TOTALEMENT MUET : `addToCart()` commence par
                    // `if (!this.canAddToCart) return;` et ne dit rien. Le caissier
                    // aurait tapé plusieurs fois sans comprendre. En retombant sur
                    // l'ouverture du wizard, il retrouve le bandeau d'indisponibilité
                    // (`itemUnavailabilityBannerVisible`) qui lui explique pourquoi.
                    // Même raisonnement pour un article à prix nul.
                    if (itemHasNoChoices(brut) && this.canAddToCart) {
                        this.wizardLoading = false;
                        this.pendingItemId = null;
                        this.addToCart();
                        return;
                    }

                    const modalTarget = this.$refs.itemVariationModal;
                    // Inject item data directly so wizard doesn't depend solely on XHR interceptor
                    if (modalTarget && item) {
                        modalTarget.setAttribute('data-wizard-item-data', JSON.stringify(item));
                    }
                    modalTarget?.classList?.add("active");
                    document.body.style.overflowY = "hidden";
                    this._wizardReturnFocusEl = document.activeElement instanceof HTMLElement ? document.activeElement : null;
                    setTimeout(() => {
                        if (modalTarget && modalTarget.classList?.contains('active')) {
                            modalTarget.focus({ preventScroll: true });
                        }
                    }, 150);
                    // [PERF 2026-07-23] Contenu prêt + modal ouvert → masque l'overlay et
                    // relâche l'état pressé de la tuile (transition sans clignotement).
                    this.wizardLoading = false;
                    this.pendingItemId = null;
                }).catch((error) => {
                    // [PERF 2026-07-23] Échec → fermeture propre : overlay off, tuile relâchée,
                    // toast d'erreur. La classe .active n'a jamais été posée (aucun modal fantôme).
                    this.wizardLoading = false;
                    this.pendingItemId = null;
                    this.showItemLoadError(error);
                });
        },
        /**
         * Rouvre le modal article depuis une ligne panier (édition).
         * @param {object} cartLine — entrée `posCart/lists`
         * @param {number} index — index dans le panier
         * @param {object} [options] — `{ newLine: true }` (« Dupliquer ») : l'ajout crée une seconde ligne
         */
        openEditFromCart: function (cartLine, index, options) {
            if (!cartLine || cartLine.item_id == null) return;
            this.editingCartIndex = typeof index === 'number' ? index : null;
            // [VG-2026-10-21 C4] Copie « Dupliquer » : jamais fusionnée à l'original, elle est faite pour être ajustée.
            this.addAsNewCartLine = this.editingCartIndex === null && !!(options && options.newLine);
            // [AUDIT 2026-04-17 R2] Keep the POS channel projection on edit too.
            this.$store.dispatch('item/details', this.posItemDetailsPayload(cartLine.item_id))
                .then((res) => {
                    const item = this.normalizeLoadedItem(res.data.data);
                    this.item = item;
                    this.addons = {};
                    this.addonQuantity = {};
                    this.temp.item_variations = [];
                    this.temp.item_extras = [];
                    this.temp.item_variation_total = 0;
                    this.temp.item_extra_total = 0;
                    this.temp.name = cartLine.name;
                    this.temp.image = cartLine.image;
                    this.temp.item_id = cartLine.item_id;
                    this.temp.quantity = parseInt(cartLine.quantity, 10) > 0 ? parseInt(cartLine.quantity, 10) : 1;
                    this.temp.discount = cartLine.discount || 0;
                    this.temp.convert_price = parseFloat(cartLine.convert_price) || 0;
                    this.temp.currency_price = cartLine.currency_price;
                    this.temp.instruction = cartLine.instruction || '';
                    // [VG-2026-10-21 M3-001] Les viandes de la ligne NE SONT PAS rechargées dans `temp` :
                    // le wizard les reçoit par buildWizardRestorePayload (lu sur cartLine) et les réécrit
                    // toutes à la validation. Rechargées ici, une viande retirée dans le wizard restait
                    // dans son emplacement (le wizard n'efface jamais un <select>) et repartait en cuisine.
                    this.temp.item_variations = normalizeVariationEntries(cartLine.item_variations)
                        .filter((entry) => !this.isBridgedViandeEntry(entry));
                    // [GOAL REMARQUES 2026-10-03 · revue de convergence 3 · P1-1 · R-002] L'extra GÉNÉRIQUE
                    // « Sauce supplémentaire » n'est pas rechargé : il porte la somme des sauces en plus (produit +
                    // frites) et le wizard le reconstruit depuis les sauces NOMMÉES de l'instruction (même règle que
                    // la restauration plus bas). Rechargé, il s'ajoutait à la reconstruction : « Modifier → Valider »
                    // sans rien changer facturait une sauce de plus à chaque fois (10,40 → 10,90 → 11,40).
                    // [OWNER 2026-11-11 LOCK_POS_KIOSK_SAUCES_CRUDITES_2026-11-11] Idem pour l'extra GÉNÉRIQUE « Viande supplémentaire » :
                    // rechargé, sa case du pont partait cochée à l'ANCIENNE quantité ; le wizard ne la re-clique
                    // que si l'état coché change, donc passer de N à M viandes en plus ne déclenchait jamais
                    // onWizardBridgeExtra → le serveur facturait N alors que l'écran affichait M. Le wizard la
                    // reconstruit depuis restore.viandeSupplItems (buildWizardRestorePayload).
                    this.temp.item_extras = normalizeExtraEntries(cartLine.item_extras).filter((e) => {
                        const nom = String(e.name || (this.findExtraById(e.id) || {}).name || '').toLowerCase();
                        return !nom.includes('sauce suppl') && !/viande\s*suppl/i.test(nom);
                    });

                    _.forEach(cartLine.pos_line_addons || [], (b) => {
                        const ad = item.addons && item.addons.find((x) => String(x.id) === String(b.parent_addon_id));
                        if (ad) {
                            const q = parseInt(b.quantity, 10) > 0 ? parseInt(b.quantity, 10) : 1;
                            this.addonQuantity[ad.id] = q;
                            this.addons[ad.id] = {
                                name: b.name,
                                image: b.image,
                                item_id: b.item_id,
                                quantity: q,
                                discount: b.discount || 0,
                                currency_price: b.currency_price,
                                convert_price: parseFloat(b.convert_price) || 0,
                                item_variations: _.cloneDeep(b.item_variations),
                                item_extras: _.cloneDeep(b.item_extras),
                                item_variation_total: parseFloat(b.item_variation_total) || 0,
                                item_extra_total: parseFloat(b.item_extra_total) || 0,
                                total_price: parseFloat(b.total_price) || 0,
                                instruction: b.instruction || '',
                            };
                        }
                    });
                    if (item.addons && item.addons.length > 0) {
                        _.forEach(item.addons, (addon) => {
                            if (typeof this.addonQuantity[addon.id] === 'undefined') {
                                this.addonQuantity[addon.id] = 1;
                            }
                        });
                    }
                    this.pruneUnavailableRestoredSelections();
                    this.totalPriceSetup();
                    // Conserver la base déjà enregistrée en panier (pont wizard / ajustements), pas le prix catalogue brut
                    this.temp.convert_price = parseFloat(cartLine.convert_price) || 0;
                    this.temp.currency_price = cartLine.currency_price;
                    var item_addon_total = 0;
                    _.forEach(this.addons, (addon) => {
                        item_addon_total += (parseFloat(addon.total_price) || 0) * (parseInt(addon.quantity) || 1);
                    });
                    this.temp.total_price = parseFloat(
                        (this.temp.convert_price + this.temp.item_variation_total + this.temp.item_extra_total) *
                            this.temp.quantity +
                            item_addon_total
                    );
                    this.usePricedCartBase = true;

                    // [EDIT-RESTORE] Construire selections wizard pour restauration
                    const wizardRestore = this.buildWizardRestorePayload(cartLine, item);
                    const modalTarget = this.$refs.itemVariationModal;
                    if (modalTarget && wizardRestore) {
                        modalTarget.setAttribute('data-wizard-restore-selections', JSON.stringify(wizardRestore));
                    }
                    // Inject item data directly so the wizard doesn't depend on the XHR interceptor
                    // (which misses relative Axios URLs like "admin/item/details/123").
                    if (modalTarget && item) {
                        modalTarget.setAttribute('data-wizard-item-data', JSON.stringify(item));
                    }

                    modalTarget?.classList?.add('active');
                    document.body.style.overflowY = 'hidden';
                    this._wizardReturnFocusEl = document.activeElement instanceof HTMLElement ? document.activeElement : null;
                    setTimeout(() => {
                        if (modalTarget && modalTarget.classList?.contains('active')) {
                            modalTarget.focus({ preventScroll: true });
                        }
                    }, 150);
                })
                .catch(() => {
                    // [V7 FIX] Show error feedback — silent failure leaves cashier confused
                    this.editingCartIndex = null;
                    this.addAsNewCartLine = false; // [VG-2026-10-21 C4]
                    this.usePricedCartBase = false;
                    alertService.error(this.$t('message.something_went_wrong') || 'Erreur lors du chargement du produit.');
                });
        },
        variationModalHide: function () {
            this.editingCartIndex = null;
            this.addAsNewCartLine = false; // [VG-2026-10-21 C4]
            this.usePricedCartBase = false;
            this.item = null;
            this.resetTempState();

            if (this.$refs.itemVariationModal?.dataset?.wizardTotal) {
                delete this.$refs.itemVariationModal.dataset.wizardTotal;
            }
            this.$refs.itemVariationModal?.removeAttribute?.('data-wizard-pos-line-addons');
            this.$refs.itemVariationModal?.removeAttribute?.('data-wizard-restore-selections');

            const modalDiv = this.$refs.itemVariationModal;
            modalDiv?.classList?.remove("active");
            document.body.style.overflowY = "auto";
            const returnFocusEl = this._wizardReturnFocusEl;
            this._wizardReturnFocusEl = null;
            if (returnFocusEl && typeof returnFocusEl.focus === 'function' && document.contains(returnFocusEl)) {
                this.$nextTick(() => returnFocusEl.focus());
            }
        },
        bumpPricingToCatalog: function () {
            if (!this.usePricedCartBase || !this.item) return;
            this.usePricedCartBase = false;
            this.temp.convert_price = this.item.offer.length > 0 ? this.item.offer[0].convert_price : this.item.convert_price;
            this.temp.currency_price = this.item.offer.length > 0 ? this.item.offer[0].currency_price : this.item.currency_price;
        },
        changeVariation: function (attributeId, variationId, variationName, variationPrice) {
            const attribute = (this.item.itemAttributes || []).find((element) => String(element.id) === String(attributeId));
            const variation = this.getAttributeVariations(attribute || { id: attributeId })
                .find((entry) => String(entry.id) === String(variationId));

            if (!attribute || !variation) return;

            this.selectLegacyVariation(attribute, variation);
        },
        changeVariationAdjust: function (attributeId, variationId) {
            _.forEach(this.getAttributeVariations({ id: attributeId }), (variation) => {
                if (variation.id === variationId) {
                    this.changeVariation(attributeId, variationId, variation.name, variation.convert_price);
                }
            });
        },
        changeExtra: function (e, id, name) {
            this.setExtraQuantity({ id, name }, e.target.checked ? 1 : 0);
        },
        totalPriceSetup: function () {
            let item_variation_total = 0;
            let item_extra_total = 0;
            let item_addon_total = 0;
            _.forEach(normalizeVariationEntries(this.temp.item_variations), (selectedVariation) => {
                const itemVariations = this.getAttributeVariations({ id: selectedVariation.item_attribute_id });
                _.forEach(itemVariations, (itemVariation) => {
                    if (selectedVariation.id === itemVariation.id) {
                        item_variation_total += (parseFloat(itemVariation.convert_price) || 0) * normalizeQuantity(selectedVariation.quantity, 1);
                    }
                });
            });

            _.forEach(normalizeExtraEntries(this.temp.item_extras), (selectedExtra) => {
                _.forEach(this.item.extras, (itemExtra) => {
                    if (selectedExtra.id === itemExtra.id) {
                        item_extra_total += (parseFloat(itemExtra.convert_price) || 0) * normalizeQuantity(selectedExtra.quantity, 1);
                    }
                });
            });

            _.forEach(this.addons, (addon) => {
                item_addon_total += (addon.total_price * addon.quantity);
            });

            this.temp.item_variation_total = item_variation_total;
            this.temp.item_extra_total = item_extra_total;
            var catalogBase =
                parseFloat(this.item.offer.length > 0 ? this.item.offer[0].convert_price : this.item.convert_price) || 0;
            if (!this.usePricedCartBase) {
                this.temp.convert_price = catalogBase;
            }
            var baseUnit = this.usePricedCartBase ? parseFloat(this.temp.convert_price) || 0 : catalogBase;
            this.temp.total_price = parseFloat(
                (baseUnit + this.temp.item_variation_total + this.temp.item_extra_total) * this.temp.quantity +
                    item_addon_total
            );
        },
        quantityUp: function () {
            this.bumpPricingToCatalog();
            if (this.temp.quantity === 0) {
                this.temp.quantity = 1;
            }
            this.totalPriceSetup();
        },
        quantityIncrement: function () {
            this.bumpPricingToCatalog();
            this.temp.quantity++;
            if (this.temp.quantity <= 0) {
                this.temp.quantity = 1;
            }
            this.totalPriceSetup();
        },
        quantityDecrement: function () {
            this.bumpPricingToCatalog();
            this.temp.quantity--;
            if (this.temp.quantity <= 0) {
                this.temp.quantity = 1;
            }
            this.totalPriceSetup();
        },
        addonQuantityUp: function (id) {
            this.bumpPricingToCatalog();
            const addon = this.getAddonById(id);
            if (this.isAddonUnavailable(addon) && typeof this.addons[id] === "undefined") {
                this.addonQuantity[id] = 1;
                return;
            }
            if (typeof this.addonQuantity[id] !== "undefined") {
                if (this.addonQuantity[id] === 0) {
                    this.addonQuantity[id] = 1;
                }
            }
            if (typeof this.addons[id] !== "undefined") {
                this.addons[id].quantity = this.addonQuantity[id];
            }

            this.totalPriceSetup();
        },
        addonQuantityIncrement: function (id) {
            this.bumpPricingToCatalog();
            const addon = this.getAddonById(id);
            if (this.isAddonUnavailable(addon)) {
                return;
            }
            if (typeof this.addonQuantity[id] !== "undefined") {
                this.addonQuantity[id]++;
                if (this.addonQuantity[id] <= 0) {
                    this.addonQuantity[id] = 1;
                }
                if (typeof this.addons[id] !== "undefined") {
                    this.addons[id].quantity = this.addonQuantity[id];
                }
                this.totalPriceSetup();
            }
        },
        addonQuantityDecrement: function (id) {
            this.bumpPricingToCatalog();
            if (typeof this.addonQuantity[id] !== "undefined") {
                this.addonQuantity[id]--;
                if (this.addonQuantity[id] <= 0) {
                    this.addonQuantity[id] = 1;
                }
                if (typeof this.addons[id] !== "undefined") {
                    this.addons[id].quantity = this.addonQuantity[id];
                }
                this.totalPriceSetup();
            }
        },
        changeAddon: function (addon) {
            this.bumpPricingToCatalog();
            if (this.isAddonUnavailable(addon) && typeof this.addons[addon.id] === "undefined") {
                return;
            }
            if (typeof this.addons[addon.id] === "undefined") {
                this.addons[addon.id] = {
                    name: addon.addon_item_name,
                    image: addon.thumb,
                    item_id: addon.item_addon_id,
                    quantity: this.addonQuantity[addon.id],
                    discount: 0,
                    currency_price: addon.offer.length > 0 ? addon.offer[0].currency_price : addon.addon_item_currency_price,
                    convert_price: addon.offer.length > 0 ? addon.offer[0].convert_price : addon.addon_item_convert_price,
                    item_variations: {
                        variations: {},
                        names: {}
                    },
                    item_extras: {
                        extras: [],
                        names: []
                    },
                    item_variation_total: addon.variation_total_convert_price,
                    item_extra_total: 0,
                    total_price: addon.total_convert_price,
                    instruction: "",
                };
                if (typeof addon.variations !== 'undefined' && addon.variations && Object.keys(addon.variations).length !== 0) {
                    _.forEach(addon.variations, (variationId, attributeId) => {
                        this.addons[addon.id].item_variations.variations[attributeId] = variationId;
                    });

                }
                if (addon.variation_names.length > 0) {
                    _.forEach(addon.variation_names, (variation) => {
                        this.addons[addon.id].item_variations.names[variation.attribute_name] = variation.name;
                    });
                }
            } else {
                delete this.addons[addon.id];
            }
            this.totalPriceSetup();
        },
        /** Menus regroupés passés par le wizard si le clic .addon n’a pas rempli `this.addons`. */
        readWizardBundledAddons: function () {
            var el = this.$refs.itemVariationModal;
            if (!el || typeof el.getAttribute !== 'function') return [];
            var raw = el.getAttribute('data-wizard-pos-line-addons');
            if (!raw) return [];
            try {
                var arr = JSON.parse(raw);
                return Array.isArray(arr) ? arr : [];
            } catch (e) {
                return [];
            }
        },
        /**
         * [P0-01 2026-09-30] Id CANONIQUE d'une viande : celui du PREMIER attribut viande
         * qui porte ce nom.
         *
         * Le wizard (zone gelée) construit ses tuiles en dédoublonnant les variations par
         * nom sur l'ensemble des attributs « Viande N », et ne conserve que l'id rencontré
         * en premier. C'est sous CET id qu'il lit le compte d'une viande. Toute restauration
         * qui emploie l'id d'un autre attribut désigne la bonne viande pour la base mais
         * une tuile inexistante pour l'écran — et disparaît donc en silence.
         *
         * On reproduit ici, à l'identique, l'ordre de déduplication du wizard. Repli sur
         * l'id d'origine si aucun attribut ne correspond : mieux vaut l'ancien comportement
         * qu'une clé inventée.
         */
        /** Relais de test vers le helper pur `posViandeCanonique` (voir son en-tête). */
        idViandeCanonique: function (item, nomViande, idParDefaut) {
            return idViandeCanonique(item, nomViande, idParDefaut);
        },
        /**
         * [EDIT-RESTORE] Reconstruit les selections wizard à partir d'une ligne panier
         * pour pré-remplir le wizard lors de l'édition.
         */
        buildWizardRestorePayload: function (cartLine, item) {
            const restore = {
                viandes: {},
                sauces: {},
                sauceOrder: [],
                garnitures: {},
                supplements: {},
                menuChoice: 'none',
                pain: null,
                accompagnement: null,
                sauceSingle: null,
                // [T-DOUBLON 2026-08-19 · GOAL owner] NE JAMAIS renvoyer ici
                // l'instruction complète de la ligne : le wizard FROZEN
                // (public/js/pos-wizard.js:3981) ré-emballe `instructionText`
                // entre crochets à chaque validation, et régénère lui-même toute
                // la composition depuis `selections`. Lui repasser le bloc entier
                // faisait donc réimprimer la composition une 2e fois, crochetée,
                // sur le ticket cuisine ET le KDS (les assainisseurs préservent
                // les `[...]` verbatim — garantie FOOD-SAFETY allergènes, à ne pas
                // toucher). Repro terrain 2026-08-19 : après retrait de l'oignon,
                // la cuisine lisait « Salade, Tomate » ET « Salade, Tomate, Oignon ».
                // On ne restaure donc que ce que le wizard ne sait pas reconstruire.
                instruction: extractCashierNote(cartLine.instruction, cartLine.name),
                fritesGrande: false,
                fritesCheddar: false,
                sauceFrites: {},
                sauceFritesOrder: [],
                // [X4 FIX] boissonChoice restored from menu_restore
                boissonChoice: null,
                // [X5 FIX] viandeSupplItems restored from menu_restore
                viandeSupplItems: {},
                // [Y1 FIX] Carry cart line quantity so wizard itemQuantity stays in sync
                _cartQuantity: parseInt(cartLine.quantity, 10) > 0 ? parseInt(cartLine.quantity, 10) : 1
            };

            // 1. Variations → pain, viande, sauce
            const variationEntries = normalizeVariationEntries(cartLine.item_variations);
            if (variationEntries.length > 0) {
                variationEntries.forEach((variationEntry) => {
                    // Accepter les deux formes émises par le serveur : POS
                    // (variation_name=attribut, name=valeur) et snapshot KDS
                    // (attribute_name=attribut, variation_name=valeur).
                    // Sans ce repli, une ligne à plusieurs sauces restaurait
                    // la sauce par défaut du wizard et écrasait le choix client.
                    //
                    // [ULTRA-AUDIT 2026-09-26 · P0-01] `attribute_name` DOIT être vérifié
                    // EN PREMIER, jamais `variation_name`. Ce dernier existe dans LES DEUX
                    // formes mais ne PORTE PAS le même sens selon laquelle : forme POS,
                    // c'est l'attribut ("Viande 2") ; forme snapshot KDS, c'est la VALEUR
                    // ("Poulet mariné"). L'ancien ordre testait `variation_name` d'abord —
                    // pour une entrée snapshot KDS, ça affectait donc la VALEUR à `attrName`
                    // ("poulet mariné" ne contient jamais "viande"), la branche de
                    // correspondance entière était silencieusement sautée, et le choix
                    // disparaissait de la restauration. Repro terrain (rapport propriétaire) :
                    // Tacos XL 3 viandes ajouté puis rouvert via "Modifier" → la modale ne
                    // rechargeait qu'UNE seule viande. `attribute_name` n'existe QUE dans la
                    // forme snapshot (jamais posé par `setVariationQuantity`, ligne ~785),
                    // donc le vérifier en premier ne casse jamais la forme POS native.
                    const attrName = variationEntry.attribute_name || variationEntry.variation_name || variationEntry.attribute || '';
                    const varName = variationEntry.attribute_name ? variationEntry.variation_name : (variationEntry.name || '');
                    const attrLower = attrName.toLowerCase();
                    
                    // Pain / Galette — match by exact attrName first, then fallback
                    if (attrLower.includes('pain') || attrLower.includes('galette')) {
                        let painAttr = item.itemAttributes?.find(a => (a.name || '').toLowerCase() === attrLower);
                        if (!painAttr) {
                            painAttr = item.itemAttributes?.find(a => {
                                const n = (a.name || '').toLowerCase();
                                return n.includes('pain') || n.includes('galette');
                            });
                        }
                        if (painAttr && item.variations && item.variations[painAttr.id]) {
                            const painVar = item.variations[painAttr.id].find(v => v.name === varName);
                            if (painVar) restore.pain = painVar.id;
                        }
                    }
                    // Viande (compter les occurrences)
                    // [N2 FIX] Match the attribute by its exact name (attrName) first, not generic find.
                    // This handles "Viande 1" / "Viande 2" as separate attributes correctly.
                    else if (attrLower.includes('viande') || attrLower.includes('meat')) {
                        // 1st pass: find attribute whose name matches attrName exactly (case-insensitive)
                        let viandeAttr = item.itemAttributes?.find(a =>
                            (a.name || '').toLowerCase() === attrLower
                        );
                        // 2nd pass fallback: any attribute containing 'viande' or 'meat'
                        if (!viandeAttr) {
                            viandeAttr = item.itemAttributes?.find(a => {
                                const n = (a.name || '').toLowerCase();
                                return n.includes('viande') || n.includes('meat');
                            });
                        }
                        if (viandeAttr && item.variations && item.variations[viandeAttr.id]) {
                            const viandeVar = item.variations[viandeAttr.id].find(v => v.name === varName);
                            if (viandeVar) {
                                // [P0-01 · RAPPORT_DEV_CAISSE_2026-09-24 — reproduit par l'écran 2026-09-30]
                                // Les ids de variation diffèrent PAR ATTRIBUT pour un même nom de
                                // viande, alors que les tuiles du wizard (zone gelée) sont
                                // dédoublonnées par nom sur le premier attribut : restaurer l'id
                                // d'un attribut secondaire désignait une tuile inexistante et la
                                // viande disparaissait de l'écran, en silence. Mesure, cause racine
                                // et remède : helpers/posViandeCanonique.js.
                                const key = 'v_' + idViandeCanonique(item, viandeVar.name, viandeVar.id);
                                restore.viandes[key] = (restore.viandes[key] || 0) + normalizeQuantity(variationEntry.quantity, 1);
                            }
                        }
                    }
                    // Sauce (première = gratuite) — match by exact attrName first, then fallback
                    else if (attrLower.includes('sauce')) {
                        let sauceAttr = item.itemAttributes?.find(a => (a.name || '').toLowerCase() === attrLower);
                        if (!sauceAttr) {
                            sauceAttr = item.itemAttributes?.find(a => (a.name || '').toLowerCase().includes('sauce'));
                        }
                        if (sauceAttr && item.variations && item.variations[sauceAttr.id]) {
                            const sauceVar = item.variations[sauceAttr.id].find(v => v.name === varName);
                            if (sauceVar) {
                                const key = 's_' + sauceVar.id;
                                if (!restore.sauceOrder.includes(key)) {
                                    restore.sauces[key] = true;
                                    restore.sauceOrder.push(key);
                                }
                                // Sauce unique (omelettes, snacking)
                                if (restore.sauceOrder.length === 1) {
                                    restore.sauceSingle = sauceVar.id;
                                }
                            }
                        }
                    }
                    // Accompagnement (assiettes : riz, frites, salade) — match by exact attrName first
                    else if (attrLower.includes('accompagnement') || attrLower.includes('riz') || attrLower.includes('salade')) {
                        let accompAttr = item.itemAttributes?.find(a => (a.name || '').toLowerCase() === attrLower);
                        if (!accompAttr) {
                            accompAttr = item.itemAttributes?.find(a => {
                                const n = (a.name || '').toLowerCase();
                                return n.includes('accompagnement') || n.includes('riz') || n.includes('salade');
                            });
                        }
                        if (accompAttr && item.variations && item.variations[accompAttr.id]) {
                            const accompVar = item.variations[accompAttr.id].find(v => v.name === varName);
                            if (accompVar) restore.accompagnement = accompVar.id;
                        }
                    }
                });
            }

            // 2. Extras → garnitures, suppléments, sauces extras, sauce frites
            const extraEntries = normalizeExtraEntries(cartLine.item_extras);
            if (extraEntries.length > 0) {
                extraEntries.forEach((extraEntry) => {
                    const extraName = extraEntry.name || extraEntry.extra_name || '';
                    const extra = item.extras?.find(e => e.name === extraName);
                    if (!extra) return;

                    const extraLower = extraName.toLowerCase();
                    const isFree = parseFloat(extra.convert_price) <= 0;

                    // The POS uses one generic billing extra for every sauce
                    // after the first. It is not an actual sauce choice: the
                    // immutable instruction restores those named flavours
                    // below. Treating it as `s_<id>` makes an unchanged edit
                    // look like a third sauce and adds €0.50 on every reopen.
                    if (extraLower.includes('sauce suppl')) {
                        return;
                    }
                    // [OWNER 2026-11-11 LOCK_POS_KIOSK_SAUCES_CRUDITES_2026-11-11] « Viande supplémentaire » n'est pas un supplément à tuile
                    // (le wizard l'exclut du bloc Suppléments) : restauré en `p_<id>` il était facturé sans
                    // être visible. Les viandes en plus NOMMÉES sont reconstruites depuis l'instruction plus bas.
                    if (/viande\s*suppl/i.test(extraLower)) {
                        return;
                    }

                    // Sauce frites (menu)
                    if (extraLower.includes('sauce') && (extraLower.includes('frites') || extraLower.includes('frite'))) {
                        const key = 'sf_' + extra.id;
                        if (!restore.sauceFritesOrder.includes(key)) {
                            restore.sauceFrites[key] = true;
                            restore.sauceFritesOrder.push(key);
                        }
                    }
                    // Grande portion / Cheddar (menu)
                    else if (extraLower.includes('grande') && extraLower.includes('portion')) {
                        restore.fritesGrande = true;
                    }
                    // [GOAL AUDIT 2026-09-03] `fritesCheddar` désigne l'option de MENU
                    // « Cheddar Fondu » (pos-wizard.js:195 FRITES_CHEDDAR_PRICE, libellé
                    // « Avec Cheddar Fondu » à :2120). La carte porte AUSSI un supplément
                    // payant nommé simplement « Cheddar » (groupes `supplement` et
                    // `supplement_bol`, 30 lignes à 0,90 €). Tester le seul mot « cheddar »
                    // faisait tomber ce supplément ici : à la réouverture d'une ligne du
                    // panier sa tuile revenait NON sélectionnée et la caisse facturait
                    // 1,00 € au lieu de 0,90 €. On exige donc les DEUX mots, exactement
                    // comme la branche « grande » + « portion » juste au-dessus, qui n'a
                    // jamais eu ce défaut. Le supplément retombe alors sur le cas général
                    // des suppléments payants plus bas.
                    else if (extraLower.includes('cheddar') && extraLower.includes('fondu')) {
                        restore.fritesCheddar = true;
                    }
                    // [EDIT-RESTORE FIX 2026-08-16] Sauce (gratuite OU payante) — DOIT être
                    // vérifié AVANT le catch-all "isFree" ci-dessous. Le wizard offre la
                    // 1ère sauce gratuite ("1ère gratuite" affiché à l'écran) : avec l'ancien
                    // ordre, isFree===true faisait tomber CETTE sauce dans `garnitures` (comme
                    // tomate/oignon) au lieu de `sauces`, donc restore.sauceOrder restait vide
                    // et le wizard rouvrait sur son propre choix par défaut — reproduit en
                    // conditions réelles : sauce Andalouse choisie → ré-ouverture affichait
                    // Algérienne (1ère de la liste), pas le choix réel du client.
                    else if (extraLower.includes('sauce')) {
                        const key = 's_' + extra.id;
                        if (!restore.sauceOrder.includes(key)) {
                            restore.sauces[key] = true;
                            restore.sauceOrder.push(key);
                        }
                        // Sauce unique (omelettes, snacking) — même règle que la branche
                        // variation ci-dessus : la 1ère sauce rencontrée devient sauceSingle,
                        // gratuite ou non (aligné sur le comportement variation existant).
                        if (restore.sauceOrder.length === 1) {
                            restore.sauceSingle = extra.id;
                        }
                    }
                    // Garnitures gratuites (tomate, oignon, salade, etc.)
                    // [OWNER 2026-11-11 LOCK_POS_KIOSK_SAUCES_CRUDITES_2026-11-11] + crudités PAYANTES (groupe 'crudite', ex. Maïs 0,90 €) :
                    // le wizard les rend dans le bloc Crudités (opt-in) — restaurées en `p_<id>` elles étaient
                    // facturées mais invisibles, et les recocher les aurait facturées deux fois.
                    else if (isFree || String(extra.group_label || '').toLowerCase() === 'crudite' || extraLower.includes('tomate') || extraLower.includes('oignon') || extraLower.includes('salade') || extraLower.includes('cornichon')) {
                        restore.garnitures['c_' + extra.id] = true;
                    }
                    // Supplément payant
                    else {
                        restore.supplements['p_' + extra.id] = true;
                    }
                });
            }

            // [test-e2e fix A-001 round-1 2026-08-16] Explicitly mark EXCLUDED garnitures
            // as false, not just included ones as true. Root cause: the loop above only
            // ever wrote restore.garnitures[key] = true for extras PRESENT in the cart
            // line's item_extras. pos-wizard.js restores via
            // `Object.assign(selections, restored)` (public/js/pos-wizard.js ~L5055),
            // which REPLACES selections.garnitures WHOLESALE — it does not merge key by
            // key against the wizard's own name-aware defaults (cruditeDefaultIncluded).
            // Any garniture key ABSENT from this payload reads as `undefined !== false`
            // downstream (e.g. pos-wizard.js ~L1788/2280/2841), so the wizard silently
            // treats it as included again — reintroducing an explicitly-excluded
            // ingredient (classic case: mutual-exclusivity "oignon" ↔ "oignons cuits")
            // on a pure reopen+confirm round-trip with zero user action.
            // Fix: mirror the EXACT bucket predicate used just above (sauceFrites /
            // fritesGrande / fritesCheddar / sauce / garniture / supplement) but run it
            // over the FULL catalog of this item's extras (item.extras), not just the
            // ones present on the cart line. Anything that lands in the "garniture"
            // bucket and wasn't already marked true gets an explicit false — this exactly
            // reconstructs the composed selections.garnitures state that existed when the
            // line was originally added (syncAndSubmit only checks IN true crudités, see
            // public/js/pos-wizard.js ~L4119-4131), so the wizard's own defaults can never
            // silently win back an intentional exclusion.
            if (item.extras && item.extras.length > 0) {
                item.extras.forEach((extra) => {
                    const key = 'c_' + extra.id;
                    if (restore.garnitures[key] === true) return; // already explicitly included above
                    const extraLower = (extra.name || '').toLowerCase();
                    const isFree = parseFloat(extra.convert_price) <= 0;
                    if (extraLower.includes('sauce') && (extraLower.includes('frites') || extraLower.includes('frite'))) return;
                    if (extraLower.includes('grande') && extraLower.includes('portion')) return;
                    // [GOAL AUDIT 2026-09-05] Ce test DOIT refléter exactement la
                    // classification ci-dessus (« cheddar » ET « fondu »). Depuis le
                    // correctif du supplément Cheddar, « cheddar » seul y désignait aussi
                    // le supplément payant à 0,90 € : le miroir n'en était plus un. Sans
                    // effet observable aujourd'hui (le supplément retombe de toute façon
                    // hors des garnitures), mais une divergence entre les deux listes est
                    // exactement ce qui a produit le défaut de facturation d'origine.
                    if (extraLower.includes('cheddar') && extraLower.includes('fondu')) return;
                    if (extraLower.includes('sauce')) return;
                    // [OWNER 2026-11-11 LOCK_POS_KIOSK_SAUCES_CRUDITES_2026-11-11] miroir exact du classement ci-dessus (groupe 'crudite').
                    const isGarniture = isFree || String(extra.group_label || '').toLowerCase() === 'crudite' || extraLower.includes('tomate') || extraLower.includes('oignon') || extraLower.includes('salade') || extraLower.includes('cornichon');
                    if (!isGarniture) return; // paid supplement not selected — leave unset, not our concern here
                    restore.garnitures[key] = false;
                });
            }

            // [ORDER-INTEGRITY 2026-09-16] The POS bills sauces after the first one
            // through one catalogue extra named "Sauce supplémentaire". That billing
            // line deliberately has no flavour name, while the generated immutable
            // instruction has the complete intent: `Sauce : Andalouse, Algérienne`.
            // Rebuild *every* named product sauce from that instruction, even if the
            // first variation was already restored above. Otherwise reopening a line
            // silently drops every paid sauce and a cashier sees only the generic
            // billing label.
            if (cartLine.instruction) {
                // The compact ticket can put viandes and sauces on one physical
                // line (`Viandes : … Sauce : …`), so do not require Sauce to begin
                // a line here.
                const sauceMatch = cartLine.instruction.match(/\bSauce\s*:\s*([^\n]+)/i);
                const productSauceAttribute = item.itemAttributes?.find((attribute) => {
                    const name = (attribute.name || '').toLowerCase();
                    return name.includes('sauce') && !name.includes('frite');
                });
                const productSauces = productSauceAttribute && item.variations
                    ? (item.variations[productSauceAttribute.id] || [])
                    : [];

                if (sauceMatch && productSauces.length > 0) {
                    // [GOAL REMARQUES 2026-10-03 · revue de convergence 4 · R-070/R-002] La caisse colle la
                    // rubrique suivante à la dernière sauce par une ESPACE (« …, Samouraï Supplément : Cheddar
                    // (+0,90 €) ») : on coupe la liste à la première rubrique collée et on retire les montants,
                    // sinon la dernière sauce ne correspondait à rien et disparaissait à la modification.
                    // Même règle que l'écran cuisine (kdsSymbolic.splitSauceList, RUBRIQUE_COLLEE).
                    const listeSauces = sauceMatch[1]
                        .split(/\s+(?=(?:Suppléments?|Viandes?|Crudités?|Formule|BOISSON|Pain|Sauce\s+frites)\s*:)/i)[0]
                        .replace(/\([^)]*\)/g, '');
                    listeSauces.split(',').map((name) => name.trim()).filter(Boolean).forEach((sauceName) => {
                        const sauceVariation = productSauces.find((variation) => variation.name === sauceName);
                        if (!sauceVariation) return;
                        const key = 's_' + sauceVariation.id;
                        if (!restore.sauceOrder.includes(key)) {
                            restore.sauces[key] = true;
                            restore.sauceOrder.push(key);
                        }
                    });
                    if (!restore.sauceSingle && restore.sauceOrder.length > 0) {
                        restore.sauceSingle = Number(String(restore.sauceOrder[0]).replace(/^s_/, ''));
                    }
                }
            }

            // [OWNER 2026-11-11 LOCK_POS_KIOSK_SAUCES_CRUDITES_2026-11-11] Viandes EN PLUS : l'extra générique « Viande supplémentaire »
            // ne porte que la quantité, pas les viandes. L'instruction immuable a la ligne nommée
            // « Viandes en plus : 2× Kefta, Poulet mariné » (pos-wizard.js, buildTicketInstruction) :
            // on reconstruit `viandeSupplItems` = { 'v_<id canonique>': n } — la forme que lit le wizard
            // (tuiles viande dédoublonnées par nom, cf. posViandeCanonique). Sans cela, rouvrir une ligne
            // perdait les viandes en plus (ou les facturait à l'ancienne quantité).
            if (cartLine.instruction) {
                const viandesEnPlus = String(cartLine.instruction).match(/Viandes en plus\s*:\s*([^\n]+)/i);
                if (viandesEnPlus) {
                    const nomsViande = {};
                    (item.itemAttributes || []).forEach((attribute) => {
                        const n = String((attribute && attribute.name) || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
                        if (!(n.includes('viande') || n.includes('meat'))) return;
                        ((item.variations && item.variations[attribute.id]) || []).forEach((variation) => {
                            const cle = String((variation && variation.name) || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
                            if (cle && !nomsViande[cle]) nomsViande[cle] = variation;
                        });
                    });
                    viandesEnPlus[1].split(',').map((part) => part.trim()).filter(Boolean).forEach((part) => {
                        const m = part.match(/^(\d+)\s*[×x]\s*(.+)$/i);
                        const quantite = m ? parseInt(m[1], 10) : 1;
                        const nom = (m ? m[2] : part).trim();
                        const cle = nom.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
                        const variation = nomsViande[cle];
                        if (!variation || !(quantite > 0)) return;
                        const key = 'v_' + idViandeCanonique(item, variation.name, variation.id);
                        restore.viandeSupplItems[key] = (restore.viandeSupplItems[key] || 0) + quantite;
                    });
                }
            }

            // 3. Addons → menuChoice + menu_restore (sauce frites, options frites)
            if (cartLine.pos_line_addons && cartLine.pos_line_addons.length > 0) {
                const firstAddon = cartLine.pos_line_addons[0];
                const addonId = firstAddon.parent_addon_id;
                restore.menuChoice = 'addon_' + addonId;

                // Restaurer les extras menu depuis menu_restore (stocké par le wizard)
                if (firstAddon.menu_restore) {
                    const mr = firstAddon.menu_restore;
                    if (mr.fritesGrande) restore.fritesGrande = true;
                    if (mr.fritesCheddar) restore.fritesCheddar = true;
                    if (mr.sauceFrites && typeof mr.sauceFrites === 'object') {
                        restore.sauceFrites = Object.assign({}, mr.sauceFrites);
                    }
                    if (Array.isArray(mr.sauceFritesOrder) && mr.sauceFritesOrder.length > 0) {
                        restore.sauceFritesOrder = mr.sauceFritesOrder.slice();
                    }
                    // [X4 FIX] Restore boissonChoice from menu_restore
                    if (mr.boissonChoice != null) {
                        restore.boissonChoice = mr.boissonChoice;
                    }
                    // [X5 FIX] Restore viandeSupplItems from menu_restore
                    if (mr.viandeSupplItems && typeof mr.viandeSupplItems === 'object') {
                        restore.viandeSupplItems = Object.assign({}, mr.viandeSupplItems);
                    }
                }
            }

            return restore;
        },
        /**
         * [GOAL #6 2026-10-02] Ajoute au produit parent la quantité de « Sauce supplémentaire » due aux
         * sauces FRITES au-delà de la 1ʳᵉ (affichées +0,50 € mais jamais facturées). Recalculé à chaque
         * construction du payload depuis les choix du wizard — jamais cumulé sur `temp`, donc idempotent
         * à l'édition d'une ligne. Sans cet extra sur le parent, on n'invente rien : le défaut est journalisé.
         */
        withFritesSauceSupplements: function (entries, extraQty) {
            if (!(extraQty > 0)) return entries;
            var sauceExtra = findSauceSupplementExtra(this.item && this.item.extras);
            var sauceExtraId = sauceExtra ? normalizeId(sauceExtra.id) : null;
            if (sauceExtraId === null || this.isModifierUnavailable(sauceExtra)) {
                console.warn('[POS] 2e sauce frites non facturable : le produit parent n\'a pas d\'extra « Sauce supplémentaire ».');
                return entries;
            }
            var existing = entries.find((entry) => entry.id === sauceExtraId);
            var rest = entries.filter((entry) => entry.id !== sauceExtraId);
            rest.push({
                id: sauceExtraId,
                quantity: (existing ? normalizeQuantity(existing.quantity, 1) : 0) + extraQty,
                name: sauceExtra.name,
                unit_price: parseFloat(sauceExtra.convert_price) || 0,
            });
            return rest;
        },
        /** Une seule ligne panier : principal + `pos_line_addons` (menu, etc.) */
        buildPosCartMainPayload: function () {
            var quantity = parseInt(this.temp.quantity) > 0 ? parseInt(this.temp.quantity) : 1;
            var bridgedWizardTotal = parseFloat(this.$refs.itemVariationModal?.dataset?.wizardTotal || 0) || 0;
            var wizardCartDisplay = this.$refs.itemVariationModal?.dataset?.wizardCartDisplay || '';
            // The generic paid extra is correct for server billing but is not a
            // useful cashier instruction. Prefer the named, immutable wizard line
            // already written to `temp.instruction` so the cart visibly shows each
            // selected sauce and remains faithful after edit/reopen.
            var selectedSauces = String(this.temp.instruction || '').match(/\bSauce\s*:\s*([^\n]+)/i);
            if (selectedSauces && selectedSauces[1].trim()) {
                var cartDisplayLines = String(wizardCartDisplay).split('\n').filter(Boolean);
                var sauceLineIndex = cartDisplayLines.findIndex((line) => /^\s*sauce\s*:/i.test(line));
                var namedSauceLine = 'Sauce: ' + selectedSauces[1].trim();
                if (sauceLineIndex >= 0) cartDisplayLines[sauceLineIndex] = namedSauceLine;
                else cartDisplayLines.push(namedSauceLine);
                wizardCartDisplay = cartDisplayLines.join('\n');
            }
            var wizardBundled = this.readWizardBundledAddons();
            var addonTotal = 0;
            var pos_line_addons = [];

            // Wizard bundled addons take priority: they carry menu_extras + menu_restore.
            // Only fall back to Vue's this.addons when the wizard is not active.
            var extraFritesSauces = 0;
            if (wizardBundled.length > 0) {
                wizardBundled.forEach((b) => {
                    var line = _.cloneDeep(b);
                    // [GOAL #6 2026-10-02] « Grande Portion » / « Cheddar Fondu » de la formule étaient
                    // AFFICHÉS +1,00 € mais jamais envoyés comme ids d'extras → jamais facturés. On les
                    // rattache à la ligne addon (ids uniquement : PricingService facture, pas le client).
                    var billable = formulaOptionExtras(line.menu_restore, this.getAddonById(line.parent_addon_id), line.item_id);
                    if (billable.length > 0) {
                        line.item_extras = billable;
                        // [GOAL REMARQUES 2026-10-03 · revue vague 3 · P2-1] Le serveur facture ces options sur
                        // la ligne FORMULE : leur valeur y est portée aussi à l'AFFICHAGE (elle restait dans
                        // « total wizard − addons », donc sur la ligne du sandwich). Le total du panier ne
                        // change pas ; offrir une option la retire désormais de la bonne ligne.
                        var valeurOptions = billable.reduce((s, e) => s + (parseFloat(e.unit_price) || 0) * (parseInt(e.quantity, 10) || 1), 0);
                        line.total_price = Math.round(((parseFloat(line.total_price) || 0) + valeurOptions) * 100) / 100;
                    }
                    addonTotal += (parseFloat(line.total_price) || 0) * (parseInt(line.quantity) || 1);
                    // 2ᵉ sauce frites et suivantes : +0,50 € chacune, portées par l'extra générique du parent.
                    // [Revue de convergence 3 · P1-2] … seulement si la formule CONTIENT des frites (même règle que
                    // l'affichage des sauces frites du wizard : « frite » ou « menu » dans le nom). « Boisson Seule »
                    // garde les sélections de frites d'avant le changement de formule — elles ne se facturent pas.
                    var formuleAvecFrites = /frite|menu/i.test(String(line.name || ''));
                    if (formuleAvecFrites) {
                        extraFritesSauces += extraFritesSauceQuantity(line.menu_restore) * Math.max(1, parseInt(line.quantity, 10) || 1);
                    }
                    pos_line_addons.push(line);
                });
            // [W6 FIX] Use proper typeof check instead of comparing to string "undefined"
            // [GOAL REMARQUES 2026-10-03 · revue de convergence 2 · R-002] Jamais sur le chemin WIZARD : à la
            // modification, openEditFromCart recharge `this.addons` ; si le caissier choisit « Sans formule »
            // le wizard n'envoie aucune ligne formule et l'ancienne restait facturée. Le wizard fait foi.
            } else if (bridgedWizardTotal <= 0 && this.addons && typeof this.addons === 'object' && Object.keys(this.addons).length !== 0) {
                _.forEach(this.addons, (addon, parentKey) => {
                    const catalogAddon = this.getAddonById(parentKey);
                    if (!catalogAddon || this.isAddonUnavailable(catalogAddon)) return;
                    addonTotal += (parseFloat(addon.total_price) || 0) * (parseInt(addon.quantity) || 1);
                });
                _.forEach(this.addons, (addon, parentKey) => {
                    const catalogAddon = this.getAddonById(parentKey);
                    if (!catalogAddon || this.isAddonUnavailable(catalogAddon)) return;
                    pos_line_addons.push({
                        parent_addon_id: parentKey,
                        name: addon.name,
                        image: addon.image,
                        item_id: addon.item_id,
                        quantity: addon.quantity,
                        discount: addon.discount || 0,
                        currency_price: addon.currency_price,
                        convert_price: addon.convert_price,
                        item_variations: _.cloneDeep(addon.item_variations),
                        item_extras: _.cloneDeep(addon.item_extras),
                        item_variation_total: addon.item_variation_total,
                        item_extra_total: addon.item_extra_total,
                        instruction: addon.instruction || '',
                        total_price: addon.total_price,
                    });
                });
            }

            var effectiveLineTotal = bridgedWizardTotal > 0 ? bridgedWizardTotal : (parseFloat(this.temp.total_price) || 0);
            // [GOAL REMARQUES 2026-10-03 · revue de convergence · P0] Le total du WIZARD vaut
            // (produit + formule + options) × quantité (pos-wizard.js : « addonTotal must be multiplied by
            // itemQuantity ») : la formule se retire donc × quantité. Le chemin Vue (sans wizard) ajoute ses
            // addons UNE fois (temp.total_price) : il garde la soustraction simple.
            var addonsParUnite = bridgedWizardTotal > 0 && wizardBundled.length > 0;
            // [GOAL REMARQUES 2026-10-03 · revue de convergence 2 · R-037] Le total du wizard (zone gelée)
            // n'inclut pas les sauces FRITES au-delà de la 1ʳᵉ, mais withFritesSauceSupplements() envoie l'extra
            // « Sauce supplémentaire » que le serveur facture : on l'ajoute à l'affichage, sinon le panier
            // annonce moins que le montant encaissé. Mêmes conditions que withFritesSauceSupplements().
            var surchargeSaucesFrites = 0;
            if (bridgedWizardTotal > 0 && extraFritesSauces > 0) {
                var sauceExtraFrites = findSauceSupplementExtra(this.item && this.item.extras);
                if (sauceExtraFrites && normalizeId(sauceExtraFrites.id) !== null && !this.isModifierUnavailable(sauceExtraFrites)) {
                    surchargeSaucesFrites = extraFritesSauces * (parseFloat(sauceExtraFrites.convert_price) || 0) * quantity;
                }
            }
            var mainLineTotal = Math.max(0, effectiveLineTotal - addonTotal * (addonsParUnite ? quantity : 1)) + surchargeSaucesFrites;
            var mainUnitTotal = quantity > 0 ? (mainLineTotal / quantity) : 0;
            // [OWNER 2026-11-11 LOCK_POS_KIOSK_SAUCES_CRUDITES_2026-11-11] Un extra DEMANDÉ (quantité > 0)
            // mais indisponible (rupture survenue pendant la saisie) était retiré EN SILENCE plus bas : le
            // caissier croyait l'avoir vendu, la cuisine ne le recevait pas. Il reste retiré (on ne vend pas
            // une rupture) mais le caissier est prévenu, nommément.
            var extrasRetires = normalizeExtraEntries(this.temp.item_extras)
                .filter((entry) => normalizeQuantity(entry.quantity, 1) > 0)
                .filter((entry) => {
                    const extra = this.findExtraById(entry.id);
                    return !extra || this.isModifierUnavailable(extra);
                })
                .map((entry) => entry.name || ((this.findExtraById(entry.id) || {}).name) || ('#' + entry.id));
            if (extrasRetires.length > 0) {
                try {
                    alertService.error('Indisponible, retiré de la ligne : ' + extrasRetires.join(', ') + '. Vérifiez le total.');
                } catch (e) {
                    console.warn('[POS] extras indisponibles retirés :', extrasRetires);
                }
            }
            var adjustedBaseConvertPrice = Math.max(
                0,
                mainUnitTotal - (parseFloat(this.temp.item_variation_total) || 0) - (parseFloat(this.temp.item_extra_total) || 0)
            );

            return {
                name: this.temp.name,
                image: this.temp.image,
                item_id: normalizeId(this.temp.item_id) || this.temp.item_id,
                quantity: normalizeQuantity(this.temp.quantity, 1),
                discount: this.temp.discount,
                currency_price: this.temp.currency_price,
                convert_price: adjustedBaseConvertPrice,
                item_variations: normalizeVariationEntries(this.temp.item_variations)
                    .filter((entry) => {
                        const variation = this.findVariationById(entry.id);
                        return variation && !this.isModifierUnavailable(variation);
                    }),
                item_extras: this.withFritesSauceSupplements(
                    normalizeExtraEntries(this.temp.item_extras)
                        .filter((entry) => {
                            const extra = this.findExtraById(entry.id);
                            return extra && !this.isModifierUnavailable(extra);
                        }),
                    extraFritesSauces
                ),
                item_variation_total: this.temp.item_variation_total,
                item_extra_total: this.temp.item_extra_total,
                instruction: this.temp.instruction,
                pos_line_addons: pos_line_addons,
                cart_display: wizardCartDisplay,
            };
        },
        addToCart: function (fromValidatedWizard = false) {
            // The single-page wizard has already run its mandatory-step
            // validation before emitting `wizard:add-to-cart`. Its DOM bridge
            // updates Vue asynchronously, so applying the Vue guard a second
            // time can reject a valid edit after the wizard has closed.
            if (!fromValidatedWizard && !this.canAddToCart) return;
            var mainPayload = this.buildPosCartMainPayload();
            var editIdx = this.editingCartIndex;
            // [test-e2e fix A-004 round-1 2026-08-16] Capture the edit/add distinction
            // BEFORE finishSuccess resets this.editingCartIndex to null, so the toast
            // below can branch on it.
            var wasEdit = editIdx !== null && editIdx >= 0;
            // [VG-2026-10-21 C4] Lu AVANT finishSuccess (qui le remet à false), comme editIdx.
            var asNewLine = !wasEdit && this.addAsNewCartLine === true;
            var finishSuccess = () => {
                // Close the native container before reactive reset/unmount work.
                // The wizard overlay closes itself on a short timer; doing this
                // first prevents an edit-confirm from exposing its stale Vue
                // fallback modal after the line was already persisted.
                appService.modalHide('#item-variation-modal');
                this.editingCartIndex = null;
                this.addAsNewCartLine = false; // [VG-2026-10-21 C4]
                this.usePricedCartBase = false;
                this.item = null;
                this.resetTempState();
                if (this.$refs.itemVariationModal?.dataset?.wizardTotal) {
                    delete this.$refs.itemVariationModal.dataset.wizardTotal;
                }
                this.$refs.itemVariationModal?.removeAttribute?.('data-wizard-pos-line-addons');
                this.itemArrays = [];

                // [test-e2e fix A-004 round-1 2026-08-16] Confirming an EDIT (reopening
                // an existing cart line, no new item) was showing "Article ajouté au
                // panier" ("Item added to cart") — misleading, since nothing was added,
                // an existing line was updated in place. Branch the toast on wasEdit.
                alertService.success(this.$t(wasEdit ? 'message.cart_line_updated' : 'message.add_to_cart'));
            };
            var finishError = () => {
                if (this.$refs.itemVariationModal?.dataset?.wizardTotal) {
                    delete this.$refs.itemVariationModal.dataset.wizardTotal;
                }
                this.$refs.itemVariationModal?.removeAttribute?.('data-wizard-pos-line-addons');
                this.itemArrays = [];
                // [VG-2026-10-21 C4] Un ajout rejeté par le panier ne reste plus muet : le wizard s'est
                // déjà fermé, sans cette alerte le caissier croit l'article en caisse.
                alertService.error(this.$t('message.something_went_wrong') || 'Une erreur est survenue. Réessayez.');
            };

            if (editIdx !== null && editIdx >= 0) {
                this.$store.dispatch('posCart/replaceCartLine', { index: editIdx, item: mainPayload })
                    .then(finishSuccess)
                    .catch(finishError);
                return;
            }

            // [VG-2026-10-21 C4] « Dupliquer » : seconde ligne, jamais fusionnée (pas de chemin optimiste/fusion).
            if (asNewLine) {
                this.$store.dispatch('posCart/addLine', mainPayload)
                    .then(() => {
                        finishSuccess();
                        this.$emit('item:added');
                    })
                    .catch(finishError);
                return;
            }

            var optimisticTempId = null;
            this.$store.dispatch('posCart/addOptimistic', { item: mainPayload })
                .then((tempId) => {
                    optimisticTempId = tempId;
                    return this.$store.dispatch('posCart/lists', [mainPayload]);
                })
                .then(() => {
                    if (optimisticTempId != null) {
                        this.$store.commit('posCart/__optimisticConfirm', optimisticTempId);
                        this.$store.commit('posCart/subtotal');
                    }
                    finishSuccess();
                    // [POS-CATEGORY-FIRST 2026-06-23 /goal] New line taken →
                    // signal the parent to return to the category grid hub.
                    this.$emit('item:added');
                })
                .catch(() => {
                    if (optimisticTempId != null) {
                        this.$store.commit('posCart/__optimisticRollback', optimisticTempId);
                        this.$store.commit('posCart/subtotal');
                    }
                    finishError();
                });
        },
    },
    watch: {
        'temp.instruction'(val) {
            // [V5 FIX] Raise cap from 190 to 500 to match API ValidJsonOrder rule (500 chars).
            // 190 was too restrictive for complex wizard-generated instructions.
            if (val.length > 500) {
                this.temp.instruction = val.slice(0, 500);
                this.instructionError = this.$t("message.special_instructions_limit");
            }
            if (val.length <= 500) {
                this.instructionError = "";
            }
        }
    },

    mounted() {
        this._posTileClickHandler = (event) => this.handleNativeTileClick(event);
        // [PERF 2026-07-23 POS-instant-open] Préchauffe au survol/à l'appui (délégation
        // document, comme le click handler ci-dessus). Nettoyé au beforeUnmount.
        this._posTilePrewarmHandler = (event) => this.handleTilePrewarm(event);
        this.$nextTick(() => {
            document?.addEventListener?.('click', this._posTileClickHandler, true);
            document?.addEventListener?.('pointerdown', this._posTilePrewarmHandler, true);
            document?.addEventListener?.('pointerover', this._posTilePrewarmHandler, true);
        });

        // [WIZARD-SUBMIT] The pos-wizard.js dispatches 'wizard:add-to-cart' on the modal element
        // instead of clicking the (potentially disabled) Vue button.
        // This listener calls addToCart() directly, bypassing the :disabled guard.
        const modal = this.$refs.itemVariationModal;
        if (modal) {
            modal.addEventListener('wizard:add-to-cart', () => {
                // The frozen wizard owns the complete composition until it emits
                // this event. Its hidden textarea can be updated too late for Vue
                // on a fast cashier click, which used to persist only the generic
                // paid extra "Sauce supplémentaire" and lose the selected flavour
                // names. Read the rendered, non-price ticket synchronously before
                // serialising the cart line; this is display/composition data only,
                // never a client price source.
                const wizardTicket = modal.querySelector('#pos-wizard-root .ticket-content')?.textContent?.trim();
                if (wizardTicket) {
                    this.temp.instruction = wizardTicket;
                }
                const wizardTotal = parseFloat(modal.dataset?.wizardTotal || 0);
                if (wizardTotal > 0) {
                    this.temp.total_price = wizardTotal;
                }
                this.addToCart(true);
            });
        }
    },
    beforeUnmount() {
        if (this._posTileClickHandler) {
            document?.removeEventListener?.('click', this._posTileClickHandler, true);
            this._posTileClickHandler = null;
        }
        if (this._posTilePrewarmHandler) {
            document?.removeEventListener?.('pointerdown', this._posTilePrewarmHandler, true);
            document?.removeEventListener?.('pointerover', this._posTilePrewarmHandler, true);
            this._posTilePrewarmHandler = null;
        }
    },

}
</script>

<style scoped>
/*
 * [PROPRIETAIRE 2026-08-28] Les huit teintes des choix de personnalisation.
 * Pales a dessein : le texte est sombre par-dessus, et le choix retenu (fond orange de
 * marque) doit continuer de sauter aux yeux au milieu d'elles.
 */
.opt-choix { border-color: transparent; }
.opt-t1 { background: #FFE8D6; border-color: #F0BF97 !important; }
.opt-t2 { background: #DFEFE4; border-color: #A8D2B6 !important; }
.opt-t3 { background: #DEEAF7; border-color: #A6C3E3 !important; }
.opt-t4 { background: #F7E2EE; border-color: #E0AECB !important; }
.opt-t5 { background: #FFF0C9; border-color: #EBD08C !important; }
.opt-t6 { background: #E8E0F5; border-color: #C0B0E0 !important; }
.opt-t7 { background: #D9EEEB; border-color: #9FCFC9 !important; }
.opt-t8 { background: #FBE0DA; border-color: #EAB2A5 !important; }

/* =============================================================================
   ItemComponent — POS V5 Design Convergence (refonte 2026-05-02)
   -----------------------------------------------------------------------------
   Mission : CV1-POS-DESIGN-CONVERGENCE-001
   Doc plan : §3.2
   - Tiles produits stylisées via :deep() override dans PosComponent.vue
     (tokens V5 unifiés). On ne redéfinit pas ici pour ne pas fragmenter.
   - Modal item variation : chrome refondu en warm V5 (cf. .pos-v5-item-modal*).
   ============================================================================= */

/* =============================================================================
   POS V5 R2 — Tiles produits avec photo hero (layout vertical : visual + body)
   ============================================================================= */
.pos-v5-tile.pos-item-tile {
    /* Reset de l'ancien flex-col items-center forcé */
    display: flex;
    flex-direction: column;
    background: var(--pos-v5-bg-panel);
    border: 1px solid var(--pos-v5-border);
    border-radius: var(--pos-v5-radius-lg);
    overflow: hidden;
    cursor: pointer;
    appearance: none;
    text-align: left;
    font-family: var(--pos-v5-font-sans);
    color: inherit;
    padding: 0 !important;
    box-shadow: var(--pos-v5-shadow-sm);
    transition:
        transform var(--pos-v5-duration-base) var(--pos-v5-ease-bounce),
        border-color var(--pos-v5-duration-fast) var(--pos-v5-ease-standard),
        box-shadow var(--pos-v5-duration-base) var(--pos-v5-ease-standard);
    min-height: 0;
}
.pos-v5-tile.pos-item-tile:hover:not(.is-unavailable):not(:disabled) {
    transform: translateY(-2px);
    border-color: var(--pos-v5-brand-red);
    box-shadow: var(--pos-v5-shadow-lift);
}
.pos-v5-tile.pos-item-tile:active:not(.is-unavailable):not(:disabled) {
    transform: translateY(0);
}
.pos-v5-tile.pos-item-tile:focus-visible {
    outline: var(--pos-v5-focus-width) solid var(--pos-v5-focus-color);
    outline-offset: var(--pos-v5-focus-offset);
}

/* Photo visual (hero 4/3) */
.pos-v5-tile__visual {
    position: relative;
    aspect-ratio: 4 / 3;
    background: var(--pos-v5-bg-subtle);
    overflow: hidden;
    flex-shrink: 0;
}
/* [CAISSE COMPACTE 2026-11-24 · propriétaire « agrandir au maximum l'espace »] Écran de caisse bas (≤ 900 px de
   haut : 1280×720, 1366×768, 1536×864) : la photo passe de 4/3 à 16/9. Mesuré à 1366×768 : une tuile fait 280 px de
   haut dont 173 de photo — une seule rangée de produits entière à l'écran. En 16/9 la photo fait 130 px, la tuile
   237 : deux rangées entières. La photo reste cadrée au centre (`object-fit: cover`) ; au-delà de 900 px, inchangé. */
@media (max-height: 900px) {
    .pos-v5-tile__visual {
        aspect-ratio: 16 / 9;
    }
}
/* [CAISSE COMPACTE 2026-11-24] Grand écran : le nombre de colonnes suit la LARGEUR réelle au lieu de s'arrêter à 4
   (`xl:grid-cols-4`). Mesuré à 1920×1080 : 4 tuiles de 370 × 369 px, soit 8 produits par écran ; avec une tuile
   d'au moins 230 px, 6 colonnes — 12 à 18 produits visibles. De 1280 à 1440 px : toujours 4 colonnes. */
@media (min-width: 1280px) {
    .pos-v5-grid {
        grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
    }
}
.pos-v5-tile__image {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
    transition: transform var(--pos-v5-duration-slow) var(--pos-v5-ease-standard);
}
.pos-v5-tile.pos-item-tile:hover:not(.is-unavailable) .pos-v5-tile__image {
    transform: scale(1.06);
}
.pos-v5-tile__visual-fallback {
    width: 100%;
    height: 100%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 36px;
    color: var(--pos-v5-ink-muted);
}

/* Body (name + price + add) */
.pos-v5-tile__body {
    padding: var(--pos-v5-space-3);
    display: flex;
    flex-direction: column;
    gap: var(--pos-v5-space-2);
    flex: 1;
    min-height: 84px;
}
.pos-v5-tile__name {
    margin: 0;
    color: var(--pos-v5-ink);
    font-size: var(--pos-v5-text-body) !important;
    font-weight: var(--pos-v5-weight-bold) !important;
    line-height: var(--pos-v5-leading-snug) !important;
    /* [CAISSE-INGREDIENTS 2026-06-04] flex:1 retiré : le nom + la description
       s'empilent en haut, le pied (prix) reste collé en bas via margin-top:auto. */
    text-transform: capitalize;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    text-align: left;
}
/* [CAISSE-INGREDIENTS 2026-06-04] Ingrédients sous le nom, muté, 2 lignes max. */
.pos-v5-tile__desc {
    margin: calc(-1 * var(--pos-v5-space-1)) 0 0 0;
    color: var(--pos-v5-ink-soft);
    font-size: var(--pos-v5-text-caption);
    line-height: var(--pos-v5-leading-snug);
    text-align: left;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
}
.pos-v5-tile__foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--pos-v5-space-2);
    margin-top: auto;
}
.pos-v5-tile__price {
    margin: 0;
    font-family: var(--pos-v5-font-sans);
    font-feature-settings: "tnum";
    font-variant-numeric: tabular-nums;
    font-size: var(--pos-v5-text-body-lg) !important;
    font-weight: var(--pos-v5-weight-extrabold) !important;
    color: var(--pos-v5-brand-red) !important;
    line-height: 1;
}
.pos-v5-tile__add {
    width: 32px;
    height: 32px;
    border-radius: 50%;
    background: var(--pos-v5-bg-subtle);
    color: var(--pos-v5-ink);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    transition:
        background var(--pos-v5-duration-fast) var(--pos-v5-ease-standard),
        color var(--pos-v5-duration-fast) var(--pos-v5-ease-standard),
        transform var(--pos-v5-duration-fast) var(--pos-v5-ease-bounce);
}
.pos-v5-tile__add i {
    line-height: 1;
}
.pos-v5-tile.pos-item-tile:hover:not(.is-unavailable) .pos-v5-tile__add {
    background: var(--pos-v5-brand-red);
    color: var(--pos-v5-ink-on-red);
    transform: scale(1.08);
}

/* Unavailable overlay (pos-item-86-badge devient un overlay full surface) */
.pos-v5-tile__overlay,
.pos-item-86-badge {
    position: absolute;
    inset: 0;
    z-index: 2;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgba(194, 30, 47, 0.86);
    color: var(--pos-v5-ink-on-red);
    font-family: var(--pos-v5-font-sans);
    font-size: var(--pos-v5-text-h6);
    font-weight: var(--pos-v5-weight-extrabold);
    letter-spacing: var(--pos-v5-tracking-caps);
    text-transform: uppercase;
    text-align: center;
    padding: var(--pos-v5-space-2);
    backdrop-filter: blur(2px);
    /* Reset des anciens placement / radius */
    top: auto;
    right: auto;
    border-radius: 0;
    box-shadow: none;
    line-height: 1.1;
}
/* When pos-item-86-badge is OUTSIDE the tile__visual (legacy compat — no longer used) */
.pos-item-tile > .pos-item-86-badge:not(.pos-v5-tile__overlay) {
    inset: auto;
    top: 8px;
    right: 8px;
    padding: 4px 8px;
    border-radius: 999px;
    font-size: 10px;
    background: rgba(194, 30, 47, 0.92);
    backdrop-filter: none;
    box-shadow: 0 2px 6px rgba(26, 26, 26, 0.18);
}

.pos-item-tile.is-unavailable {
    opacity: 0.55;
    pointer-events: none;
    filter: grayscale(0.4);
}

/* =============================================================================
   [PERF 2026-07-23 POS-instant-open] Feedback instantané au clic tuile
   - .is-pending : tuile pressée + mini-spinner dans le badge « + » (< 16 ms).
   - .pos-tile-loading-overlay : overlay « Chargement… » plein écran (mime le fond
     du modal) affiché tant que item/details n'est pas revenu → l'ouverture est
     perçue comme instantanée même sur un premier clic à froid.
   ============================================================================= */
.pos-v5-tile.pos-item-tile.is-pending {
    transform: scale(0.97);
    border-color: var(--pos-v5-brand-red);
    box-shadow: var(--pos-v5-shadow-lift);
}
.pos-v5-tile.pos-item-tile.is-pending .pos-v5-tile__add {
    background: var(--pos-v5-brand-red);
    color: var(--pos-v5-ink-on-red);
}
.pos-v5-tile.pos-item-tile.is-pending .pos-v5-tile__add i {
    display: none;
}
.pos-v5-tile.pos-item-tile.is-pending .pos-v5-tile__add::after {
    content: "";
    width: 14px;
    height: 14px;
    border-radius: 50%;
    border: 2px solid rgba(255, 255, 255, 0.5);
    border-top-color: #fff;
    animation: pos-tile-spin 0.6s linear infinite;
}

.pos-tile-loading-overlay {
    position: fixed;
    inset: 0;
    z-index: 60;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgba(0, 0, 0, 0.6);
    animation: pos-tile-loading-in 0.12s ease-out;
}
.pos-tile-loading-card {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 14px;
    padding: 28px 34px;
    border-radius: var(--pos-v5-radius-xl, 20px);
    background: #fff;
    box-shadow: 0 18px 48px rgba(26, 26, 26, 0.28);
    min-width: 200px;
}
.pos-tile-loading-spinner {
    width: 40px;
    height: 40px;
    border-radius: 50%;
    border: 4px solid var(--pos-v5-bg-subtle, #f1f1f5);
    border-top-color: var(--pos-v5-brand-red, #f4501e);
    animation: pos-tile-spin 0.7s linear infinite;
}
.pos-tile-loading-label {
    font-family: var(--pos-v5-font-sans);
    font-size: var(--pos-v5-text-body, 14px);
    font-weight: var(--pos-v5-weight-bold, 700);
    color: var(--pos-v5-ink, #1a1a1a);
    letter-spacing: 0.2px;
}
@keyframes pos-tile-spin {
    to { transform: rotate(360deg); }
}
@keyframes pos-tile-loading-in {
    from { opacity: 0; }
    to { opacity: 1; }
}
@media (prefers-reduced-motion: reduce) {
    .pos-tile-loading-overlay { animation: none; }
    .pos-tile-loading-spinner,
    .pos-v5-tile.pos-item-tile.is-pending .pos-v5-tile__add::after { animation: none; }
}

.pos-add-to-cart-sticky {
    position: sticky;
    bottom: 0;
    z-index: 5;
    background: #fff;
    padding-top: 8px;
    padding-bottom: 2px;
}
/* Wizard shell: footer is a flex column — not sticky inside scroll */
.pos-v4-item-wizard-footer.pos-add-to-cart-sticky {
    position: relative;
    padding-top: 0;
    padding-bottom: 0;
}

/* =============================================================================
   POS V5 Item Modal (variation modal léger — produits sans wizard kiosk)
   -----------------------------------------------------------------------------
   Le wizard kiosk reste FROZEN. Ce modal sert pour les produits simples
   (boisson avec taille, dessert avec variantes, etc.) — refonte chrome warm V5.
   ============================================================================= */
.pos-v5-item-modal :deep(.modal-dialog) {
    border-radius: var(--pos-v5-radius-xl) !important;
    box-shadow: var(--pos-v5-shadow-modal) !important;
    background: var(--pos-v5-bg-panel) !important;
    border: 1px solid var(--pos-v5-border) !important;
    font-family: var(--pos-v5-font-sans);
}

.pos-v5-item-modal__head {
    background: linear-gradient(180deg, var(--pos-v5-brand-red-faint), var(--pos-v5-bg-panel) 80%);
    border-bottom: 1px solid var(--pos-v5-border) !important;
    padding: var(--pos-v5-space-4) var(--pos-v5-space-5) var(--pos-v5-space-3) !important;
}

.pos-v5-item-modal__foot {
    background: var(--pos-v5-bg-panel) !important;
    box-shadow: var(--pos-v5-shadow-sticky-top);
}

/* CTA "Ajouter au panier — X €" : pleine largeur, brand gradient, ombre soft */
.pos-v5-item-add-cta {
    background: linear-gradient(135deg, var(--pos-v5-brand-red), var(--pos-v5-brand-red-dark)) !important;
    border: 0;
    box-shadow: var(--pos-v5-shadow-cta);
    min-height: var(--pos-v5-tap-large);
    letter-spacing: var(--pos-v5-tracking-tight);
    transition: all var(--pos-v5-duration-fast) var(--pos-v5-ease-bounce);
}
.pos-v5-item-add-cta:hover:not(:disabled) {
    transform: translateY(-1px);
    box-shadow: 0 12px 28px rgba(244, 80, 30, 0.32);
}

/* Attribute / variation cards within the modal body */
.pos-v5-item-modal :deep(.modal-body) > * {
    font-family: var(--pos-v5-font-sans);
}

/* Respecte reduced-motion */
@media (prefers-reduced-motion: reduce) {
    .pos-v5-item-add-cta { transition: none !important; }
    .pos-v5-item-add-cta:hover:not(:disabled) { transform: none; }
}
</style>
