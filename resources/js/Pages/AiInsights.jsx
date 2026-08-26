import SidebarHeader from '@/Layouts/SidebarHeaderLayout';
import { Head, Link, router } from '@inertiajs/react';
import React, { useState } from 'react';
import axios from 'axios';

// Motorun dondurdugu bilesenler [0, 1] araliginda; arayuzde yuzde olarak
// gosteriliyor. Tek satirlik bir yardimci, cunku dort yerde tekrarlaniyor.
const toPercent = (value) => `${Math.round((value ?? 0) * 100)}%`;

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
            setError(
                err.response?.data?.detail ||
                    'Yapay Zeka motoruyla iletişim kurulurken bir hata oluştu.',
            );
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
        <SidebarHeader auth={auth} pageTitle="AI Insights">
            <Head title="AI Insights" />

            <div className="flex flex-col gap-4 sm:gap-8 pb-6 sm:pb-10 px-1 sm:px-0 mt-2 sm:mt-0">
                {/* 🧠 GÖREV EŞLEŞTİRME MOTORU BİLEŞENİ */}
                <div className="bg-[#160d33]/80 backdrop-blur-xl p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-purple-500/20 shadow-2xl flex flex-col relative overflow-hidden">
                    <h3 className="text-white font-black text-base sm:text-lg tracking-tight mb-2 uppercase relative z-10 flex items-center gap-2">
                        🧠 Predictive Matcher
                    </h3>
                    <p className="text-slate-400 text-xs sm:text-sm mb-4 relative z-10">
                        Choose a project task and let our AI analyze the required skills to
                        recommend the best-suited team members from your talent pool. Just describe
                        the task, and watch the magic happen!
                    </p>

                    <form onSubmit={handleAiMatch} className="space-y-4 relative z-10">
                        {/* GERCEK KART SECICI.
                            Backend `card_id`'yi bastan beri kabul ediyordu ama
                            arayuzun secebilecegi bir kart yoktu; sozlesmenin
                            zengin yarisi (gorevin gercek complexity_level'i ve
                            card_skill uzerindeki asgari seviye talepleri)
                            uretimde hic kullanilmiyordu.
                            Serbest metin yolu KALDI: varsayilan secenek. */}
                        <div className="flex flex-col gap-1.5">
                            <label
                                htmlFor="card-picker"
                                className="text-[10px] sm:text-xs font-black text-purple-400 uppercase tracking-wider"
                            >
                                Task
                            </label>
                            <select
                                id="card-picker"
                                value={selectedCardId}
                                onChange={handleCardChange}
                                className="w-full p-3 rounded-xl border border-purple-500/30 bg-[#0d0722]/60 text-white text-xs sm:text-sm outline-hidden focus:ring-2 focus:ring-purple-500 transition-all"
                            >
                                <option value="">Free text only (no task context)</option>
                                {assignableCards.map((card) => (
                                    <option key={card.id} value={card.id}>
                                        {card.sprint_name ? `${card.sprint_name} — ` : ''}
                                        {card.title} ({card.complexity_level}★)
                                    </option>
                                ))}
                            </select>

                            {/* Secilen kartla birlikte motora GERCEKTEN ne
                                gidiyor: gorunmez yan etki birakmiyoruz. */}
                            {selectedCard && (
                                <div className="flex flex-wrap items-center gap-1.5 mt-1">
                                    <span className="text-[9px] text-slate-500 font-bold uppercase tracking-tighter">
                                        Sent to the engine:
                                    </span>
                                    <span className="text-[8px] sm:text-[9px] bg-indigo-500/10 text-indigo-300 px-1.5 py-0.5 rounded-sm border border-indigo-500/20 font-bold uppercase">
                                        complexity {selectedCard.complexity_level}
                                    </span>
                                    {selectedCard.required_skills.length === 0 ? (
                                        <span className="text-[8px] sm:text-[9px] text-slate-500 font-bold uppercase">
                                            no curated skill requirements
                                        </span>
                                    ) : (
                                        selectedCard.required_skills.map((skill) => (
                                            <span
                                                key={skill.id}
                                                className="text-[8px] sm:text-[9px] bg-purple-500/10 text-purple-300 px-1.5 py-0.5 rounded-sm border border-purple-500/20 font-bold uppercase"
                                            >
                                                {skill.name} ≥ {skill.min_required_level}
                                            </span>
                                        ))
                                    )}
                                </div>
                            )}
                        </div>

                        <textarea
                            value={taskDescription}
                            onChange={(e) => setTaskDescription(e.target.value)}
                            placeholder="Example: Develop a responsive web application using React and Node.js..."
                            className="w-full p-3 sm:p-4 rounded-xl border border-purple-500/30 bg-[#0d0722]/60 text-white placeholder-slate-500 text-xs sm:text-sm focus:ring-2 focus:ring-purple-500 focus:border-transparent outline-hidden transition-all resize-none"
                            rows="3"
                            required
                        />
                        <button
                            type="submit"
                            disabled={loading}
                            className="w-full sm:w-auto px-6 py-3 bg-linear-to-r from-purple-600 to-indigo-600 hover:from-purple-700 hover:to-indigo-700 text-white font-black text-xs sm:text-sm uppercase tracking-wider rounded-xl transition duration-300 disabled:opacity-50 flex items-center justify-center gap-2 shadow-[0_0_15px_rgba(168,85,247,0.3)]"
                        >
                            {loading ? 'Analyzing...' : '🎯 Find Best Match'}
                        </button>
                    </form>

                    {/* Hata Mesajı Alanı */}
                    {error && (
                        <div className="mt-4 p-3 bg-pink-500/10 border border-pink-500/20 text-pink-400 rounded-xl text-xs relative z-10 animate-pulse">
                            {error}
                        </div>
                    )}

                    {/* 🚀 AI SONUÇLARI PANELİ */}
                    {aiResults && (
                        <div className="mt-6 space-y-4 relative z-10 border-t border-white/10 pt-4 animate-fadeIn">
                            <div className="flex justify-between items-center mb-2">
                                <h4 className="text-xs sm:text-sm font-black text-purple-400 uppercase tracking-wider">
                                    Match Results:
                                </h4>
                                <span className="text-[10px] sm:text-xs text-slate-500 font-bold uppercase tracking-wider bg-[#0d0722]/50 px-3 py-1 rounded-lg border border-purple-500/10">
                                    Total Candidates: {aiResults.length}
                                </span>
                            </div>

                            {/* Skorun ne OLMADIGI, skorun yaninda yaziyor. Motor bir
                                uyum endeksi uretiyor; hicbir yerde bir basari
                                olasiligina kalibre edilmis degil (docs/MATCHING.md,
                                "Calibration"). Arayuzun bunu ima etmemesi gerekir. */}
                            <p className="text-[10px] sm:text-xs text-slate-500 mb-2">
                                Fit index: how much of what the task asks for this person has, how
                                deep, and how current. Not a probability of success.
                            </p>

                            {/* Dugmenin NEDEN olmadigini soyleyen tek satir.
                                Sessizce eksik bir aksiyon, kullaniciya
                                "burada yapilacak bir sey yok" der; oysa
                                yapilacak sey var, sadece bir kart secmek
                                gerekiyor. */}
                            {canAssign && !selectedCard && (
                                <p className="text-[10px] sm:text-xs text-amber-400/80 mb-2">
                                    Pick a task above to assign someone straight from these results.
                                </p>
                            )}

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-3 sm:gap-4">
                                {currentResults.map((result, idx) => {
                                    // 🌟 MUTLAK İNDEKS HESAPLAMASI (Taç Koruması İçin)
                                    const absoluteIdx = (currentPage - 1) * itemsPerPage + idx;
                                    const isTopMatch = absoluteIdx === 0;

                                    return (
                                        /* Kart ARTIK bir <Link> DEGIL.
                                           Sebep: icine bir "ata" dugmesi
                                           giriyor ve bir <a> icindeki
                                           <button> hem gecersiz HTML hem de
                                           her tiklamada profil sayfasina
                                           gitme riski demekti. Profile giden
                                           link, ait oldugu yere -- ismin
                                           kendisine -- tasindi. */
                                        <div
                                            key={result.user_id}
                                            className={`group block p-3 sm:p-4 rounded-xl border transition-all duration-300 hover:shadow-[0_0_20px_rgba(168,85,247,0.15)] ${
                                                isTopMatch
                                                    ? 'border-emerald-500/40 bg-emerald-500/5 shadow-[0_0_15px_rgba(16,185,129,0.1)]'
                                                    : 'border-white/5 bg-white/5 hover:bg-white/10'
                                            }`}
                                        >
                                            <div className="flex justify-between items-start gap-2">
                                                <div className="min-w-0">
                                                    <Link
                                                        href={route('user.profile', result.user_id)}
                                                        className="font-bold text-xs sm:text-sm text-slate-200 block truncate hover:text-purple-400 transition-colors"
                                                    >
                                                        {result.name} {isTopMatch && '👑'}
                                                    </Link>

                                                    {/* YETENEK VE ROZETLERİN BİRLEŞTİĞİ ALAN */}
                                                    <div className="flex flex-wrap gap-1 mt-1.5">
                                                        {/* 1. Önce Yetenekleri (Skills) Mor Renkte Bas */}
                                                        {result.matched_skills &&
                                                            result.matched_skills.map((s, i) => (
                                                                <span
                                                                    key={`skill-${i}`}
                                                                    className="text-[8px] sm:text-[9px] bg-purple-500/10 text-purple-300 px-1.5 py-0.5 rounded-sm border border-purple-500/20 font-bold uppercase shadow-xs"
                                                                >
                                                                    {s}
                                                                </span>
                                                            ))}

                                                        {/* 2. Sonra Rozetleri (Badges) Turuncu Renkte Bas */}
                                                        {result.badges &&
                                                            result.badges.map((badge, i) => (
                                                                <span
                                                                    key={`badge-${i}`}
                                                                    className="text-[8px] sm:text-[9px] bg-amber-500/10 text-amber-400 px-1.5 py-0.5 rounded-sm border border-amber-500/20 font-bold uppercase shadow-xs flex items-center gap-1"
                                                                >
                                                                    {badge}
                                                                </span>
                                                            ))}

                                                        {/* 3. Gorevin istedigi ama kiside OLMAYAN
                                                            yetenekler. Skorun neden dustugunu
                                                            gosteren tek alan bu; eksigi saklamak
                                                            skoru aciklanamaz yapar. */}
                                                        {result.explanation?.missing_skills?.map(
                                                            (skill, i) => (
                                                                <span
                                                                    key={`missing-${i}`}
                                                                    title="Required by the task, not on this profile"
                                                                    className="text-[8px] sm:text-[9px] bg-slate-500/5 text-slate-500 px-1.5 py-0.5 rounded-sm border border-dashed border-slate-500/30 font-bold uppercase shadow-xs"
                                                                >
                                                                    {skill}
                                                                </span>
                                                            ),
                                                        )}
                                                    </div>
                                                </div>
                                                <div className="text-right shrink-0">
                                                    <span
                                                        className={`text-base sm:text-lg font-black ${result.match_score > 70 ? 'text-emerald-400' : result.match_score > 40 ? 'text-amber-400' : 'text-slate-400'}`}
                                                    >
                                                        %{result.match_score}
                                                    </span>
                                                    <span className="text-[8px] text-slate-500 block uppercase font-bold tracking-tighter">
                                                        Match
                                                    </span>
                                                </div>
                                            </div>

                                            {/* İlerleme Çubuğu */}
                                            <div className="w-full bg-white/5 h-1 rounded-full mt-3 overflow-hidden">
                                                <div
                                                    className={`h-full transition-all duration-1000 ${isTopMatch ? 'bg-emerald-500' : 'bg-purple-500'}`}
                                                    style={{ width: `${result.match_score}%` }}
                                                />
                                            </div>

                                            {/* Skoru olusturan dort bilesen. Motor bunlari
                                                zaten donduruyor; gostermek, rakamin nereden
                                                geldigini kullanicinin dogrulayabilmesi demek.
                                                Agirliklarla carpilip toplandiklarinda
                                                yukaridaki yuzdeyi verirler. */}
                                            {result.explanation?.components && (
                                                <div className="flex flex-wrap gap-x-3 gap-y-1 mt-2 text-[8px] sm:text-[9px] text-slate-500 font-bold uppercase tracking-tighter">
                                                    <span title="Share of the task's required skills this person has">
                                                        Coverage{' '}
                                                        {toPercent(
                                                            result.explanation.components.coverage,
                                                        )}
                                                    </span>
                                                    <span title="How their level compares with the level the task asks for">
                                                        Level{' '}
                                                        {toPercent(
                                                            result.explanation.components
                                                                .proficiency_fit,
                                                        )}
                                                    </span>
                                                    <span title="How far the matched skills are from expiring">
                                                        Fresh{' '}
                                                        {toPercent(
                                                            result.explanation.components.freshness,
                                                        )}
                                                    </span>
                                                    <span title="Text similarity between task and profile - a tie-breaker only">
                                                        Text{' '}
                                                        {toPercent(
                                                            result.explanation.components.text_sim,
                                                        )}
                                                    </span>
                                                </div>
                                            )}

                                            {/* 🎯 "ATA" DUGMESI — oneri
                                                dongusunu kapatan parca.
                                                Yalnizca gercek bir kart
                                                secildiginde anlamli: serbest
                                                metin yolunda atanacak bir
                                                gorev YOKTUR, o yuzden orada
                                                dugme degil aciklama gosterilir.
                                                Gorunurluk `canAssign` ile
                                                sinirli; asil karar sunucudaki
                                                'assign-tasks' gate'i. */}
                                            {canAssign && selectedCard && (
                                                <div className="mt-3 pt-2 border-t border-white/5 flex items-center justify-between gap-2">
                                                    <span className="text-[8px] sm:text-[9px] text-slate-500 font-bold uppercase tracking-tighter truncate">
                                                        {selectedCard.title}
                                                    </span>
                                                    <button
                                                        type="button"
                                                        onClick={() => handleAssign(result.user_id)}
                                                        disabled={
                                                            assignState[result.user_id] ===
                                                                'saving' ||
                                                            isAssigned(result.user_id)
                                                        }
                                                        title={
                                                            isAssigned(result.user_id)
                                                                ? 'Already assigned to this task'
                                                                : 'Assign this person to the selected task'
                                                        }
                                                        className="shrink-0 px-3 py-1.5 rounded-lg text-[9px] sm:text-[10px] font-black uppercase tracking-wider transition-all border bg-emerald-500/15 text-emerald-300 border-emerald-500/30 hover:bg-emerald-500/25 disabled:opacity-40 disabled:cursor-not-allowed"
                                                    >
                                                        {assignState[result.user_id] === 'saving'
                                                            ? 'Assigning...'
                                                            : isAssigned(result.user_id)
                                                              ? '✓ Assigned'
                                                              : 'Assign'}
                                                    </button>
                                                </div>
                                            )}

                                            {assignState[result.user_id] === 'error' && (
                                                <p className="mt-1 text-[9px] text-pink-400 font-bold">
                                                    Assignment failed.
                                                </p>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>

                            {/* 🌟 SAYFALAMA OKLARI (Sadece 1 Sayfadan Fazla Veri Varsa Göster) */}
                            {totalPages > 1 && (
                                <div className="flex items-center justify-center gap-4 mt-6 pt-4 border-t border-white/5">
                                    <button
                                        onClick={handlePrevPage}
                                        disabled={currentPage === 1}
                                        className="p-2 sm:p-2.5 rounded-full bg-[#160d33] hover:bg-purple-500/20 border border-purple-500/30 disabled:opacity-30 disabled:cursor-not-allowed transition-all duration-300"
                                    >
                                        <svg
                                            className="w-4 h-4 sm:w-5 sm:h-5 text-purple-400"
                                            fill="none"
                                            stroke="currentColor"
                                            viewBox="0 0 24 24"
                                        >
                                            <path
                                                strokeLinecap="round"
                                                strokeLinejoin="round"
                                                strokeWidth="3"
                                                d="M15 19l-7-7 7-7"
                                            />
                                        </svg>
                                    </button>

                                    <span className="text-[10px] sm:text-xs text-purple-300 font-black uppercase tracking-widest bg-[#0d0722]/80 px-4 py-1.5 rounded-xl border border-purple-500/20 shadow-[0_0_10px_rgba(168,85,247,0.1)]">
                                        Page {currentPage} / {totalPages}
                                    </span>

                                    <button
                                        onClick={handleNextPage}
                                        disabled={currentPage === totalPages}
                                        className="p-2 sm:p-2.5 rounded-full bg-[#160d33] hover:bg-purple-500/20 border border-purple-500/30 disabled:opacity-30 disabled:cursor-not-allowed transition-all duration-300"
                                    >
                                        <svg
                                            className="w-4 h-4 sm:w-5 sm:h-5 text-purple-400"
                                            fill="none"
                                            stroke="currentColor"
                                            viewBox="0 0 24 24"
                                        >
                                            <path
                                                strokeLinecap="round"
                                                strokeLinejoin="round"
                                                strokeWidth="3"
                                                d="M9 5l7 7-7 7"
                                            />
                                        </svg>
                                    </button>
                                </div>
                            )}
                        </div>
                    )}
                </div>

                {/* 📌 Talent Optimization Matrix (Gerçek Veri) */}
                <div className="bg-[#160d33]/80 backdrop-blur-xl p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-purple-500/20 shadow-2xl flex flex-col relative overflow-hidden">
                    <h3 className="text-white font-black text-base sm:text-lg tracking-tight mb-4 sm:mb-6 uppercase relative z-10">
                        Talent Optimization Matrix
                    </h3>

                    <div className="overflow-x-auto scrollbar-thin scrollbar-thumb-purple-500/20 relative z-10 pb-2">
                        <table className="w-full text-left border-collapse min-w-[600px] sm:min-w-full">
                            <thead>
                                <tr className="text-slate-500 text-[9px] sm:text-[10px] font-black uppercase tracking-widest border-b border-white/10">
                                    <th className="pb-2 sm:pb-3 pl-2 w-1/3">Employee</th>
                                    <th className="pb-2 sm:pb-3 w-1/4">Skill Set</th>
                                    <th className="pb-2 sm:pb-3 w-1/6">Performance Index</th>
                                    <th className="pb-2 sm:pb-3 w-1/4">Growth Potential</th>
                                    <th className="pb-2 sm:pb-3 text-right pr-4"></th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-white/5">
                                {dbTalent.map((employee, idx) => (
                                    <tr
                                        key={idx}
                                        className="group hover:bg-white/5 transition-colors"
                                    >
                                        <td className="py-3 sm:py-4 pl-2">
                                            <Link
                                                href={
                                                    employee.id
                                                        ? route('user.profile', employee.id)
                                                        : '#'
                                                }
                                                className="flex items-center gap-3 sm:gap-4 group/profile w-fit"
                                            >
                                                <div className="relative transform transition-transform duration-300 group-hover/profile:scale-105 shrink-0">
                                                    <img
                                                        src={
                                                            employee.avatar
                                                                ? `/storage/${employee.avatar}`
                                                                : `https://ui-avatars.com/api/?name=${employee.name}&background=1a0b2e&color=8b5cf6&bold=true`
                                                        }
                                                        className="w-8 h-8 sm:w-10 sm:h-10 rounded-lg sm:rounded-xl border border-purple-500/30 object-cover shadow-[0_0_10px_rgba(168,85,247,0)] group-hover/profile:shadow-[0_0_15px_rgba(168,85,247,0.4)] transition-shadow"
                                                    />
                                                    <div className="absolute -bottom-1 -right-1 w-2.5 h-2.5 sm:w-3.5 sm:h-3.5 bg-[#160d33] rounded-full flex items-center justify-center">
                                                        <div className="w-1.5 h-1.5 sm:w-2 sm:h-2 bg-emerald-500 rounded-full animate-pulse"></div>
                                                    </div>
                                                </div>
                                                <div className="flex flex-col overflow-hidden min-w-0">
                                                    <span className="text-xs sm:text-sm font-bold text-slate-200 truncate group-hover/profile:text-purple-400 transition-colors">
                                                        {employee.name}
                                                    </span>
                                                    <span className="text-[9px] sm:text-[10px] text-slate-500 truncate">
                                                        {employee.email}
                                                    </span>
                                                </div>
                                            </Link>
                                        </td>
                                        <td className="py-3 sm:py-4">
                                            <div className="flex flex-wrap gap-1">
                                                {employee.skills.map((skill, i) => (
                                                    <span
                                                        key={i}
                                                        className="text-[9px] sm:text-[10px] bg-purple-500/10 text-purple-300 px-1.5 py-0.5 rounded-sm border border-purple-500/20 font-bold uppercase whitespace-nowrap"
                                                    >
                                                        {skill}
                                                    </span>
                                                ))}
                                            </div>
                                        </td>
                                        <td className="py-3 sm:py-4">
                                            <span
                                                className={`text-xs font-black ${employee.performance > 70 ? 'text-emerald-400' : 'text-amber-400'}`}
                                            >
                                                %{employee.performance}
                                            </span>
                                        </td>
                                        <td className="py-3 sm:py-4">
                                            <span
                                                className={`text-xs font-bold whitespace-nowrap ${employee.growth_raw > 0 ? 'text-emerald-400' : employee.growth_raw < 0 ? 'text-pink-500' : 'text-slate-400'}`}
                                            >
                                                {employee.growth} Skill Gain
                                            </span>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>

                {/* 📌 Projects Insights (Gerçek Veri) */}
                <div className="bg-[#160d33]/80 backdrop-blur-xl p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-purple-500/20 shadow-2xl flex flex-col relative overflow-hidden">
                    <div className="flex justify-between items-center mb-4 sm:mb-6 relative z-10">
                        <h3 className="text-white font-black text-base sm:text-lg tracking-tight uppercase">
                            Project Insights
                        </h3>
                        <span className="text-slate-500 cursor-pointer hover:text-white text-lg sm:text-xl">
                            ⋮
                        </span>
                    </div>

                    <div className="overflow-x-auto scrollbar-thin scrollbar-thumb-purple-500/20 relative z-10 pb-2">
                        <table className="w-full text-left border-collapse min-w-[500px] sm:min-w-full">
                            <thead>
                                <tr className="text-slate-500 text-[9px] sm:text-[10px] font-black uppercase tracking-widest border-b border-white/10">
                                    <th className="pb-2 sm:pb-3 pl-2 w-1/4">Task Name</th>
                                    <th className="pb-2 sm:pb-3 w-1/4 text-center">Complexity</th>
                                    <th className="pb-2 sm:pb-3 w-1/4 text-center">
                                        Assignment Reason
                                    </th>
                                    <th className="pb-2 sm:pb-3 w-1/4">Success Confidence</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-white/5">
                                {dbProjects.map((task, idx) => (
                                    <tr
                                        key={idx}
                                        className="group hover:bg-white/5 transition-colors"
                                    >
                                        <td className="py-3 sm:py-4 pl-2">
                                            <span className="text-xs font-bold text-slate-200 uppercase tracking-wider truncate block max-w-[140px] sm:max-w-[200px]">
                                                {task.name}
                                            </span>
                                        </td>
                                        <td className="py-3 sm:py-4 text-center">
                                            <span className="text-xs font-black text-white">
                                                {task.complexity}★
                                            </span>
                                        </td>
                                        <td className="py-3 sm:py-4 text-center">
                                            <span className="text-[9px] sm:text-[10px] font-black text-slate-400 uppercase tracking-tighter bg-white/5 px-2 py-1 rounded-md whitespace-nowrap">
                                                {task.reason}
                                            </span>
                                        </td>
                                        <td className="py-3 sm:py-4 pr-4">
                                            <div className="flex flex-col gap-1.5 w-full">
                                                <div className="flex justify-between">
                                                    <span
                                                        className={`text-[9px] sm:text-[10px] font-black ${task.confidence > 50 ? 'text-emerald-400' : 'text-pink-400'}`}
                                                    >
                                                        %{task.confidence}
                                                    </span>
                                                    <span className="text-[7px] sm:text-[8px] text-slate-500 font-bold uppercase tracking-widest">
                                                        Calculated Risk
                                                    </span>
                                                </div>
                                                <div className="w-full h-1 bg-white/5 rounded-full overflow-hidden">
                                                    <div
                                                        className={`h-full transition-all duration-1000 ${task.confidence > 50 ? 'bg-emerald-500' : 'bg-pink-500'}`}
                                                        style={{ width: `${task.confidence}%` }}
                                                    ></div>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </SidebarHeader>
    );
}
