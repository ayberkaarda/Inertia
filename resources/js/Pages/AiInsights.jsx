import SidebarHeader from '@/Layouts/SidebarHeaderLayout';
import { Head, router } from '@inertiajs/react';
import React, { useState } from 'react';
import axios from 'axios';
import { useTranslation } from 'react-i18next';
import PredictiveMatcherPanel from '@/Components/AiInsights/PredictiveMatcherPanel';
import TalentOptimizationMatrix from '@/Components/AiInsights/TalentOptimizationMatrix';
import ProjectInsightsTable from '@/Components/AiInsights/ProjectInsightsTable';

// Kart secildiginde metin kutusuna yazilan varsayilan gorev tarifi.
//
// Neden metin de uretiliyor: `card_id` motora YAPILANDIRILMIS yari
// (complexity_level + card_skill talepleri) gonderiyor, ama sozlesmenin
// `description` alani hala zorunlu ve `text_sim` bileseni onu okuyor. Kart
// secildiginde kullaniciyi bos bir kutuya bakmaya birakmak, o bileseni
// bos stringle beslemek olurdu.
const describeCard = (card) => {
    if (!card) return '';
    const skills = (card.required_skills ?? []).map((s) => s.name).join(', ');
    return skills ? `${card.title} (${skills})` : card.title;
};

export default function AiInsights({
    auth,
    dbTalent = [],
    dbProjects = [],
    assignableCards = [],
    canAssign = false,
}) {
    const { t } = useTranslation();
    const [taskDescription, setTaskDescription] = useState('');
    const [aiResults, setAiResults] = useState(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);

    // '' = KART YOK, yani serbest metin yolu. Varsayilan bu: ekranin eski
    // davranisi hicbir tiklama gerektirmeden aynen calisiyor.
    const [selectedCardId, setSelectedCardId] = useState('');

    // Bu gosterimin `recommendation_events` korelasyon anahtari. Sunucu, kayit
    // satirini gercekten yazabildiyse doldurur; yazamadiysa null gelir ve
    // "ata" istegi onu hic gondermez (bkz. AiRecommendationResource).
    const [recommendationId, setRecommendationId] = useState(null);

    // user_id -> 'saving' | 'done' | 'error'
    const [assignState, setAssignState] = useState({});

    // 🌟 SAYFALAMA (PAGINATION) STATELERİ
    const [currentPage, setCurrentPage] = useState(1);
    const itemsPerPage = 6; // Her sayfada 6 kullanıcı gösterilecek

    const selectedCard =
        assignableCards.find((card) => String(card.id) === String(selectedCardId)) ?? null;

    const handleCardChange = (event) => {
        const value = event.target.value;
        setSelectedCardId(value);

        const card = assignableCards.find((item) => String(item.id) === value);
        if (card) {
            setTaskDescription(describeCard(card));
        }

        // Onceki gosterimin sonuclari yeni kartla ilgisiz; korelasyon
        // anahtarini da birakiyoruz ki bir sonraki atama YANLIS gosterime
        // baglanmasin.
        setAiResults(null);
        setRecommendationId(null);
        setAssignState({});
    };

    // 🧠 AI Motorunu Tetikleyen Fonksiyon
    const handleAiMatch = async (e) => {
        e.preventDefault();
        if (!taskDescription.trim()) return;

        setLoading(true);
        setError(null);
        setAiResults(null);
        setRecommendationId(null);
        setAssignState({});
        setCurrentPage(1); // Yeni aramada her zaman 1. sayfaya dön

        try {
            // GERIYE DONUK UYUM: kart secilmediginde govde ESKISININ AYNISI
            // kalir, yalnizca `task_description` tasir. `card_id` bir EK'tir ve
            // yalnizca gercekten bir kart secildiyse gövdeye girer; `null`
            // gondermek bile gövdenin seklini degistirmek olurdu.
            const payload = { task_description: taskDescription };
            if (selectedCard) {
                payload.card_id = selectedCard.id;
            }

            // Sürümlenmiş JSON API. Yanıt gövdesi API Resource zarfı
            // kullanır: yük `data` anahtarının altındadır.
            const response = await axios.post('/api/v1/ai/recommendations', payload);
            setAiResults(response.data.data.recommendations);
            setRecommendationId(response.data.data.recommendation_id ?? null);
        } catch (err) {
            // Sürümlenmiş uçlar hataları RFC 7807 (problem+json) ile
            // döndürür; okunabilir mesaj `detail` alanındadır.
            setError(err.response?.data?.detail || t('aiInsights:matcher.error'));
        } finally {
            setLoading(false);
        }
    };

    // 🎯 Oneri kartindan tek tiklama atama.
    //
    // Mevcut ucu kullanir: POST /tasks/{card}/assign (`tasks.assign`), yani
    // 'assign-tasks' gate'i sunucuda AYNEN calisir. Asagidaki `canAssign`
    // kontrolu o kararin aynasidir, yerine gecmez.
    const handleAssign = (userId) => {
        if (!selectedCard || !canAssign) return;

        setAssignState((state) => ({ ...state, [userId]: 'saving' }));

        router.post(
            route('tasks.assign', selectedCard.id),
            {
                user_id: userId,
                // Korelasyon anahtari YOKSA alan hic gonderilmez: sunucu o
                // atamayi "oneriden gelmedi" diye kaydeder, ki dogrusu odur.
                ...(recommendationId ? { recommendation_id: recommendationId } : {}),
            },
            {
                preserveScroll: true,
                // Oneri listesi bir React state'i; korunmazsa atamadan sonra
                // ekran bosalir ve ikinci bir kisiyi atamak icin yeniden
                // sorgu atmak gerekirdi.
                preserveState: true,
                onSuccess: () => setAssignState((state) => ({ ...state, [userId]: 'done' })),
                onError: () => setAssignState((state) => ({ ...state, [userId]: 'error' })),
            },
        );
    };

    const isAssigned = (userId) =>
        assignState[userId] === 'done' || (selectedCard?.assigned_user_ids ?? []).includes(userId);

    // 🌟 SAYFALAMA HESAPLAMALARI
    const totalPages = aiResults ? Math.ceil(aiResults.length / itemsPerPage) : 0;
    const currentResults = aiResults
        ? aiResults.slice((currentPage - 1) * itemsPerPage, currentPage * itemsPerPage)
        : [];

    const handleNextPage = () => {
        if (currentPage < totalPages) setCurrentPage(currentPage + 1);
    };

    const handlePrevPage = () => {
        if (currentPage > 1) setCurrentPage(currentPage - 1);
    };

    return (
        <SidebarHeader auth={auth} pageTitle={t('aiInsights:page.title')}>
            <Head title={t('aiInsights:page.title')} />

            <div className="flex flex-col gap-4 sm:gap-8 pb-6 sm:pb-10 px-1 sm:px-0 mt-2 sm:mt-0">
                <PredictiveMatcherPanel
                    assignableCards={assignableCards}
                    selectedCardId={selectedCardId}
                    selectedCard={selectedCard}
                    onCardChange={handleCardChange}
                    taskDescription={taskDescription}
                    onDescriptionChange={(e) => setTaskDescription(e.target.value)}
                    onSubmit={handleAiMatch}
                    loading={loading}
                    error={error}
                    aiResults={aiResults}
                    currentResults={currentResults}
                    currentPage={currentPage}
                    itemsPerPage={itemsPerPage}
                    canAssign={canAssign}
                    assignState={assignState}
                    isAssigned={isAssigned}
                    onAssign={handleAssign}
                    totalPages={totalPages}
                    onNextPage={handleNextPage}
                    onPrevPage={handlePrevPage}
                />

                <TalentOptimizationMatrix dbTalent={dbTalent} />

                <ProjectInsightsTable dbProjects={dbProjects} />
            </div>
        </SidebarHeader>
    );
}
