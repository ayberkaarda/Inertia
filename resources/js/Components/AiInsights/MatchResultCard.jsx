import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { toPercent } from '@/Components/AiInsights/formatters';

export default function MatchResultCard({
    result,
    isTopMatch,
    canAssign,
    selectedCard,
    assignStatus,
    assigned,
    onAssign,
}) {
    const { t } = useTranslation();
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
                        {result.explanation?.missing_skills?.map((skill, i) => (
                            <span
                                key={`missing-${i}`}
                                title={t('aiInsights:results.missingSkillTitle')}
                                className="text-[8px] sm:text-[9px] bg-slate-500/5 text-slate-500 px-1.5 py-0.5 rounded-sm border border-dashed border-slate-500/30 font-bold uppercase shadow-xs"
                            >
                                {skill}
                            </span>
                        ))}
                    </div>
                </div>
                <div className="text-right shrink-0">
                    <span
                        className={`text-base sm:text-lg font-black ${result.match_score > 70 ? 'text-emerald-400' : result.match_score > 40 ? 'text-amber-400' : 'text-slate-400'}`}
                    >
                        %{result.match_score}
                    </span>
                    <span className="text-[8px] text-slate-500 block uppercase font-bold tracking-tighter">
                        {t('aiInsights:results.matchLabel')}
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
                    <span title={t('aiInsights:results.components.coverageTitle')}>
                        {t('aiInsights:results.components.coverage', {
                            value: toPercent(result.explanation.components.coverage),
                        })}
                    </span>
                    <span title={t('aiInsights:results.components.levelTitle')}>
                        {t('aiInsights:results.components.level', {
                            value: toPercent(result.explanation.components.proficiency_fit),
                        })}
                    </span>
                    <span title={t('aiInsights:results.components.freshTitle')}>
                        {t('aiInsights:results.components.fresh', {
                            value: toPercent(result.explanation.components.freshness),
                        })}
                    </span>
                    <span title={t('aiInsights:results.components.textTitle')}>
                        {t('aiInsights:results.components.text', {
                            value: toPercent(result.explanation.components.text_sim),
                        })}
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
                        onClick={onAssign}
                        disabled={assignStatus === 'saving' || assigned}
                        title={
                            assigned
                                ? t('aiInsights:results.alreadyAssignedTitle')
                                : t('aiInsights:results.assignActionTitle')
                        }
                        className="shrink-0 px-3 py-1.5 rounded-lg text-[9px] sm:text-[10px] font-black uppercase tracking-wider transition-all border bg-emerald-500/15 text-emerald-300 border-emerald-500/30 hover:bg-emerald-500/25 disabled:opacity-40 disabled:cursor-not-allowed"
                    >
                        {assignStatus === 'saving'
                            ? t('aiInsights:results.assigning')
                            : assigned
                              ? t('aiInsights:results.assigned')
                              : t('aiInsights:results.assign')}
                    </button>
                </div>
            )}

            {assignStatus === 'error' && (
                <p className="mt-1 text-[9px] text-pink-400 font-bold">
                    {t('aiInsights:results.assignmentFailed')}
                </p>
            )}
        </div>
    );
}
