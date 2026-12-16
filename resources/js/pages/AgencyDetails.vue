<script setup>
import CompareToggle from '../components/compare/CompareToggle.vue';
import AdBlock from '../components/AdBlock.vue';
import { computed, nextTick, onMounted, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useAgencyDetail } from '../composables/useAgencyDetail';
import { useLanguages } from '../composables/useLanguages';
import { useWishlist } from '../composables/useWishlist';
import { useStaticText } from '../composables/useStaticText';
import { useCurrency } from '../composables/useCurrency';
import ProfileRequestForm from '../components/ProfileRequestForm.vue';

const route = useRoute();
const { agency, notFound, fetchAgency } = useAgencyDetail();
const { selectedLanguage } = useLanguages();
const { isWishlisted, toggleWishlist } = useWishlist();
const { t } = useStaticText();
// Prices arrive in AED (price_value) and are shown in the visitor's chosen currency.
const { formatPrice } = useCurrency();

function load() {
    fetchAgency(route.params.slug, selectedLanguage.value?.code);
}

onMounted(load);
watch(() => route.params.slug, load);
watch(selectedLanguage, load);
watch(
    () => agency.value?.name,
    (name) => {
        if (name) document.title = `${name} | MW Realty`;
    },
);

// See Blogs.vue for why this re-run is needed after the async fetch populates the page.
watch([agency, notFound], () => {
    nextTick(() => window.MWRealty && window.MWRealty.refresh());
});

const bioFallback = computed(() => t('agency_details.bio_fallback').replace('{name}', agency.value?.name || ''));

// Agencies may enter their website without http(s):// — link it absolutely, not as a site path.
const websiteUrl = computed(() => {
    const site = (agency.value?.website || '').trim();
    return /^https?:\/\//i.test(site) ? site : `https://${site}`;
});

function agencyAria(template, name) {
    return t(template).replace('{name}', name);
}
</script>

<template>
    <main v-if="agency">
        <div class="mw-about-progress" aria-hidden="true"><span></span></div>

        <section class="mw-about-hero">
            <div class="mw-about-hero__band">
                <div class="container-ctn">
                    <h1 class="mw-about-title" data-reveal>{{ agency.name }}</h1>
                </div>
            </div>
            <nav class="mw-about-crumb" :aria-label="t('agency_details.breadcrumb_aria')">
                <div class="container-ctn">
                    <p><router-link to="/">{{ t('agency_details.breadcrumb_home') }}</router-link><span class="mw-about-crumb__sep"> / </span><router-link to="/agencies">{{ t('agency_details.breadcrumb_agencies') }}</router-link><span class="mw-about-crumb__sep"> / </span><span>{{ agency.name }}</span></p>
                </div>
            </nav>
        </section>

        <section class="mw-agency-detail">
            <div class="container-ctn">

                <article class="mw-agency-profile" data-reveal v-ai-guide="{ key: 'agency-profile', order: 10, label: t('assistant_guide.targets.agency_profile', 'The agency: its agents, how many properties it has for sale and rent, and where it works.') }">
                    <div class="mw-agency-profile__logo">
                        <img :src="agency.logo_url || '/frontend/assets/images/placeholders/agency.svg'" :alt="agency.name" width="176" height="166">
                    </div>

                    <div class="mw-agency-profile__info">
                        <span v-if="agency.founding_year" class="mw-agency-profile__since">{{ t('agency_details.since_prefix') }} {{ agency.founding_year }}</span>

                        <div class="mw-agency-profile__head">
                            <h2 class="mw-agency-profile__name">{{ agency.name }}</h2>
                            <div class="mw-agency-profile__contacts" v-ai-guide="{ key: 'agency-contact', order: 12, label: t('assistant_guide.targets.agency_contact', 'Call, email or WhatsApp the agency.') }">
                                <a v-if="agency.phone" :href="`tel:${agency.phone}`" class="mw-agency-profile__icon-btn" :aria-label="agencyAria('agency_details.call_aria', agency.name)">
                                    <img src="/frontend/assets/images/icons/phone.svg" alt="" width="24" height="24">
                                </a>
                                <a v-if="agency.email" :href="`mailto:${agency.email}`" class="mw-agency-profile__icon-btn" :aria-label="agencyAria('agency_details.email_aria', agency.name)">
                                    <img src="/frontend/assets/images/icons/email.svg" alt="" width="24" height="24">
                                </a>
                                <a v-if="agency.whatsapp_number" :href="`https://wa.me/${agency.whatsapp_number.replace(/[^0-9]/g, '')}`" target="_blank" rel="noopener" class="mw-agency-profile__icon-btn" :aria-label="agencyAria('agency_details.whatsapp_aria', agency.name)">
                                    <img src="/frontend/assets/images/icons/whatsapp.svg" alt="" width="24" height="24">
                                </a>
                                <ProfileRequestForm profile-type="agency" :profile-slug="agency.slug" />
                            </div>
                        </div>

                        <p class="mw-agency-profile__area">
                            <img src="/frontend/assets/images/icons/location.svg" alt="" width="18" height="18">
                            {{ agency.office_address || t('agency_details.default_service_area') }}
                        </p>

                        <div class="mw-agency-profile__stats">
                            <span class="mw-agency-profile__stat"><img src="/frontend/assets/images/agency-details/icon-user-tie.svg" alt="" width="24" height="24">{{ agency.agent_count }} {{ t('agency_details.stats.total_agent') }}</span>
                            <span class="mw-agency-profile__stat"><img src="/frontend/assets/images/agency-details/icon-user-tie.svg" alt="" width="24" height="24">{{ agency.total_properties_count }} {{ t('agency_details.stats.total_properties') }}</span>
                            <span class="mw-agency-profile__stat"><img src="/frontend/assets/images/agency-details/icon-user-tie.svg" alt="" width="24" height="24">{{ agency.for_sale_count }} {{ t('agency_details.stats.for_sale') }}</span>
                            <span class="mw-agency-profile__stat"><img src="/frontend/assets/images/agency-details/icon-user-tie.svg" alt="" width="24" height="24">{{ agency.for_rent_count }} {{ t('agency_details.stats.for_rent') }}</span>
                        </div>

                        <p class="mw-agency-profile__desc">{{ agency.bio || bioFallback }}</p>
                    </div>

                    <div class="mw-agency-profile__map">
                        <iframe src="https://www.google.com/maps?q=Dubai&output=embed" :title="t('agency_details.map_title')" loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen></iframe>
                    </div>
                </article>

                <div v-if="agency.properties.length" class="mw-agency-panel" data-reveal v-ai-guide="{ key: 'agency-listings', order: 20, label: t('assistant_guide.targets.agency_listings', 'Properties listed by this agency. Tap one to see it.') }">
                    <div class="mw-agency-panel__head">
                        <h2 class="mw-agency-panel__title">{{ t('agency_details.listings_by', 'Listings by') }} {{ agency.name }} <span class="mw-agent-more__count">({{ agency.total_properties_count }})</span></h2>
                        <div class="mw-agency-panel__actions">
                            <router-link :to="{ path: '/properties', query: { agency: agency.slug } }" class="mw-btn mw-btn--outline mw-agency-panel__view-all">{{ t('agency_details.view_all') }}</router-link>
                            <div class="mw-agent-more__nav">
                                <button type="button" class="mw-arrow-btn mw-arrow-btn--prev mw-agent-more__nav-btn" data-agency-properties-prev :aria-label="t('agency_details.previous_properties_aria')">
                                    <img src="/frontend/assets/images/icons/luxury-nav-arrow.svg" alt="" width="24" height="24">
                                </button>
                                <button type="button" class="mw-arrow-btn mw-arrow-btn--next mw-agent-more__nav-btn" data-agency-properties-next :aria-label="t('agency_details.next_properties_aria')">
                                    <img src="/frontend/assets/images/icons/luxury-nav-arrow.svg" alt="" width="24" height="24">
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="mw-agent-more__track" data-agency-properties-slider>
                        <div v-for="property in agency.properties" :key="property.slug" class="mw-agent-more__slide"><article class="mw-agent-prop" v-track-impression="property.id"><CompareToggle :property="property" />
                            <div class="mw-agent-prop__media" data-card-gallery role="link" tabindex="0" @click="$router.push(`/property-details/${property.slug}`)" @keydown.enter="$router.push(`/property-details/${property.slug}`)" style="cursor: pointer;">
                                <div class="mw-agent-prop__slides" data-gallery-track>
                                    <img v-for="(image, imgIndex) in property.images" :key="imgIndex" :src="image" :alt="property.name" class="mw-agent-prop__photo" loading="lazy">
                                </div>
                                <span class="mw-badge mw-badge--success mw-agent-prop__verified">
                                    <img src="/frontend/assets/images/icons/verified.svg" alt="" width="18" height="18">
                                    {{ t('agency_details.verified') }}
                                </span>
                                <button type="button" class="mw-agent-prop__save" :class="{ 'is-saved': isWishlisted(property.id) }" :aria-label="t('agency_details.save_property_aria')" :aria-pressed="isWishlisted(property.id)" @click.stop="toggleWishlist(property.id)">
                                    <img :src="isWishlisted(property.id) ? '/frontend/assets/images/icons/heart-filled.svg' : '/frontend/assets/images/icons/heart.svg'" alt="" width="24" height="24">
                                </button>
                                <button type="button" class="mw-agent-prop__nav mw-agent-prop__nav--prev" data-gallery-prev :aria-label="t('agency_details.previous_photo_aria')" @click.stop>
                                    <img src="/frontend/assets/images/icons/chevron.svg" alt="">
                                </button>
                                <button type="button" class="mw-agent-prop__nav mw-agent-prop__nav--next" data-gallery-next :aria-label="t('agency_details.next_photo_aria')" @click.stop>
                                    <img src="/frontend/assets/images/icons/chevron.svg" alt="">
                                </button>
                                <span v-if="property.images_count" class="mw-agent-prop__count">
                                    <img src="/frontend/assets/images/icons/photo-count.svg" alt="" width="16" height="16">
                                    <span data-gallery-count>{{ property.images_count }}</span>
                                </span>
                                <div class="mw-agent-prop__overlay">
                                    <span class="mw-agent-prop__type">{{ property.type }}</span>
                                    <span class="mw-agent-prop__price">{{ formatPrice(property.price_value, property.price) }}</span>
                                </div>
                            </div>
                            <div class="mw-agent-prop__body">
                                <h3 class="mw-agent-prop__name"><router-link :to="`/property-details/${property.slug}`">{{ property.name }}</router-link></h3>
                                <p class="mw-agent-prop__location">
                                    <img src="/frontend/assets/images/icons/location.svg" alt="" width="18" height="18">
                                    {{ property.location }}
                                </p>
                                <div class="mw-agent-prop__stats">
                                    <span class="mw-agent-prop__stat"><img src="/frontend/assets/images/icons/bed.svg" alt="" width="18" height="18">{{ property.beds }}</span>
                                    <span class="mw-agent-prop__stat"><img src="/frontend/assets/images/icons/bathroom.svg" alt="" width="18" height="18">{{ property.baths }}</span>
                                    <span class="mw-agent-prop__stat"><img src="/frontend/assets/images/icons/area.svg" alt="" width="18" height="18">{{ property.area }}</span>
                                </div>
                                <div class="mw-agent-prop__actions">
                                    <a v-if="agency.email" class="mw-agent-cta mw-agent-cta--email mw-agent-cta--soft" :href="`mailto:${agency.email}`">
                                        <img src="/frontend/assets/images/icons/email.svg" alt="" width="18" height="18">{{ t('agency_details.email') }}
                                    </a>
                                    <a v-if="agency.phone" class="mw-agent-cta mw-agent-cta--call" :href="`tel:${agency.phone}`">
                                        <img src="/frontend/assets/images/icons/phone.svg" alt="" width="18" height="18">{{ t('agency_details.call_us') }}
                                    </a>
                                    <a v-if="agency.whatsapp_number" class="mw-agent-cta mw-agent-cta--whatsapp" :href="`https://wa.me/${agency.whatsapp_number.replace(/[^0-9]/g, '')}`" target="_blank" rel="noopener">
                                        <img src="/frontend/assets/images/icons/whatsapp.svg" alt="" width="18" height="18">{{ t('agency_details.whatsapp') }}
                                    </a>
                                </div>
                            </div>
                        </article></div>
                    </div>
                </div>

                <div v-if="agency.agents.length" class="mw-agency-panel" data-reveal v-ai-guide="{ key: 'agency-agents', order: 30, label: t('assistant_guide.targets.agency_agents', 'The agents who work here. Tap one to contact them.') }">
                    <div class="mw-agency-panel__head">
                        <h2 class="mw-agency-panel__title">{{ t('agency_details.agents_panel_title') }}</h2>
                        <div class="mw-agency-panel__actions">
                            <router-link :to="{ path: '/agents', query: { agency: agency.slug } }" class="mw-btn mw-btn--outline mw-agency-panel__view-all">{{ t('agency_details.view_all') }}</router-link>
                            <div class="mw-agent-more__nav">
                                <button type="button" class="mw-arrow-btn mw-arrow-btn--prev mw-agent-more__nav-btn" data-agency-agents-prev :aria-label="t('agency_details.previous_agents_aria')">
                                    <img src="/frontend/assets/images/icons/luxury-nav-arrow.svg" alt="" width="24" height="24">
                                </button>
                                <button type="button" class="mw-arrow-btn mw-arrow-btn--next mw-agent-more__nav-btn" data-agency-agents-next :aria-label="t('agency_details.next_agents_aria')">
                                    <img src="/frontend/assets/images/icons/luxury-nav-arrow.svg" alt="" width="24" height="24">
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="mw-agent-more__track" data-agency-agents-slider>
                        <div v-for="agent in agency.agents" :key="agent.slug" class="mw-agent-more__slide"><article class="mw-agent-card">
                            <div class="mw-agent-card__head">
                                <div class="mw-agent-card__avatar">
                                    <img :src="agent.avatar_url || '/frontend/assets/images/placeholders/avatar.svg'" :alt="agent.name" width="80" height="80" loading="lazy">
                                </div>
                                <div class="mw-agent-card__intro">
                                    <h3 class="mw-agent-card__name">{{ agent.name }}</h3>
                                    <div class="mw-agent-card__tags">
                                        <span class="mw-agent-card__tag mw-agent-card__tag--fill">{{ t('agency_details.serves_in_dubai') }}</span>
                                        <span class="mw-agent-card__tag">{{ t('agency_details.rent_prefix') }} : {{ agent.rent_count }}</span>
                                        <span class="mw-agent-card__tag">{{ t('agency_details.sell_prefix') }} : {{ agent.sell_count }}</span>
                                    </div>
                                </div>
                            </div>
                            <div class="mw-agent-card__body">
                                <p>{{ t('agency_details.years_of_experience_prefix') }}: {{ agent.years_of_experience ?? '—' }}</p>
                                <p>{{ t('agency_details.preferred_areas_prefix') }}: {{ (agent.preferred_areas || []).join(', ') || '—' }}</p>
                            </div>
                            <div class="mw-agent-card__foot">
                                <img class="mw-agent-card__logo" src="/frontend/assets/images/logo-dark.png" alt="MW Realty" width="50" height="28">
                                <span class="mw-agent-card__rule" aria-hidden="true"></span>
                                <router-link :to="`/agent-details/${agent.slug}`" class="mw-agent-card__link">
                                    {{ t('agency_details.view_details') }}
                                    <img src="/frontend/assets/images/icons/find-cta-arrow.svg" alt="" width="18" height="18">
                                </router-link>
                            </div>
                        </article></div>
                    </div>
                </div>

                <div class="mw-agency-panel" data-reveal>
                    <div class="mw-agency-panel__head">
                        <h2 class="mw-agency-panel__title">{{ t('agency_details.contact_info_title') }}</h2>
                    </div>

                    <div class="mw-agency-contact">
                        <div class="mw-agency-contact__media">
                            <img :src="agency.logo_url || '/frontend/assets/images/placeholders/agency.svg'" :alt="agency.name" width="176" height="166">
                        </div>

                        <div class="mw-agency-contact__panel">
                            <div class="mw-agency-contact__col">
                                <p v-if="agency.phone" class="mw-agency-contact__row">
                                    <img src="/frontend/assets/images/icons/phone.svg" alt="" width="24" height="24">
                                    <a :href="`tel:${agency.phone.replace(/[^\d+]/g, '')}`" class="mw-agency-contact__link">{{ agency.phone }}</a>
                                </p>
                                <p v-if="agency.email" class="mw-agency-contact__row">
                                    <img src="/frontend/assets/images/icons/email.svg" alt="" width="24" height="24">
                                    <a :href="`mailto:${agency.email}`" class="mw-agency-contact__link">{{ agency.email }}</a>
                                </p>
                                <p v-if="agency.whatsapp_number" class="mw-agency-contact__row">
                                    <img src="/frontend/assets/images/icons/whatsapp.svg" alt="" width="24" height="24">
                                    <a :href="`https://wa.me/${agency.whatsapp_number.replace(/\D/g, '')}`" target="_blank" rel="noopener" class="mw-agency-contact__link">{{ agency.whatsapp_number }}</a>
                                </p>
                            </div>

                            <div class="mw-agency-contact__col">
                                <h3 class="mw-agency-contact__subtitle">{{ t('agency_details.agency_details_subtitle') }}</h3>
                                <p v-if="agency.orn_number" class="mw-agency-contact__row">
                                    <img src="/frontend/assets/images/agency-details/icon-info.svg" alt="" width="24" height="24">
                                    {{ t('agency_details.orn_label') }}: {{ agency.orn_number }}
                                </p>
                                <p v-if="agency.website" class="mw-agency-contact__row">
                                    <img src="/frontend/assets/images/agency-details/icon-globe.svg" alt="" width="24" height="24">
                                    <a :href="websiteUrl" target="_blank" rel="noopener" class="mw-agency-contact__link">{{ agency.website }}</a>
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </section>

        <!-- Admin › Ads — at the foot of the page, above the footer. -->
        <AdBlock placement="agency-details" />
    </main>

    <main v-else-if="notFound">
        <section class="mw-about-hero">
            <div class="mw-about-hero__band">
                <div class="container-ctn">
                    <h1 class="mw-about-title">{{ t('agency_details.not_found.title') }}</h1>
                </div>
            </div>
        </section>
        <section class="mw-agency-detail">
            <div class="container-ctn">
                <p>{{ t('agency_details.not_found.message') }} <router-link to="/agencies">{{ t('agency_details.not_found.back_link') }}</router-link></p>
            </div>
        </section>
    </main>
</template>
