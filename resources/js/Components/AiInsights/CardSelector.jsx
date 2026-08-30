export default function CardSelector({ assignableCards, selectedCardId, selectedCard, onChange }) {
    return (
        /* GERCEK KART SECICI.
            Backend `card_id`'yi bastan beri kabul ediyordu ama
            arayuzun secebilecegi bir kart yoktu; sozlesmenin
            zengin yarisi (gorevin gercek complexity_level'i ve
            card_skill uzerindeki asgari seviye talepleri)
            uretimde hic kullanilmiyordu.
            Serbest metin yolu KALDI: varsayilan secenek. */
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
                onChange={onChange}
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
    );
}
