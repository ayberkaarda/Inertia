import { useTranslation } from 'react-i18next';

export default function RegisterUserForm({ isObserver, data, onChange, onSubmit }) {
    const { t } = useTranslation();
    return (
        <div
            className={`bg-[#160d33]/90 backdrop-blur-xl border border-blue-500/20 rounded-3xl p-5 sm:p-8 shadow-2xl ${isObserver ? 'opacity-60' : ''}`}
        >
            <h2 className="text-base sm:text-xl font-black text-white tracking-wide mb-6 uppercase">
                {t('admin:registerForm.title')}
            </h2>
            <form onSubmit={onSubmit} className="flex flex-col gap-4">
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label className="block text-[10px] font-bold text-slate-400 uppercase mb-2">
                            {t('admin:registerForm.nameLabel')}
                        </label>
                        <input
                            disabled={isObserver}
                            type="text"
                            value={data.name}
                            onChange={(e) => onChange('name', e.target.value)}
                            className="bg-[#0f0822] border border-blue-500/30 text-white text-sm rounded-xl w-full p-3 focus:ring-blue-500"
                            placeholder={t('admin:registerForm.namePlaceholder')}
                        />
                    </div>
                    <div>
                        <label className="block text-[10px] font-bold text-slate-400 uppercase mb-2">
                            {t('admin:registerForm.emailLabel')}
                        </label>
                        <input
                            disabled={isObserver}
                            type="email"
                            value={data.email}
                            onChange={(e) => onChange('email', e.target.value)}
                            className="bg-[#0f0822] border border-blue-500/30 text-white text-sm rounded-xl w-full p-3 focus:ring-blue-500"
                            placeholder={t('admin:registerForm.emailPlaceholder')}
                        />
                    </div>
                </div>
                <div>
                    <label className="block text-[10px] font-bold text-slate-400 uppercase mb-2">
                        {t('admin:registerForm.passwordLabel')}
                    </label>
                    <input
                        disabled={isObserver}
                        type="password"
                        value={data.password}
                        onChange={(e) => onChange('password', e.target.value)}
                        className="bg-[#0f0822] border border-blue-500/30 text-white text-sm rounded-xl w-full p-3 focus:ring-blue-500"
                        placeholder={t('admin:registerForm.passwordPlaceholder')}
                    />
                </div>
                <button
                    type="submit"
                    className="bg-blue-600 hover:bg-blue-500 text-white py-3 rounded-xl text-xs font-black transition shadow-lg shadow-blue-500/20 uppercase tracking-widest"
                >
                    {t('admin:registerForm.submit')}
                </button>
            </form>
        </div>
    );
}
