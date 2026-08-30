export default function RegisterUserForm({ isObserver, data, onChange, onSubmit }) {
    return (
        <div
            className={`bg-[#160d33]/90 backdrop-blur-xl border border-blue-500/20 rounded-3xl p-5 sm:p-8 shadow-2xl ${isObserver ? 'opacity-60' : ''}`}
        >
            <h2 className="text-base sm:text-xl font-black text-white tracking-wide mb-6 uppercase">
                Register User
            </h2>
            <form onSubmit={onSubmit} className="flex flex-col gap-4">
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label className="block text-[10px] font-bold text-slate-400 uppercase mb-2">
                            Name
                        </label>
                        <input
                            disabled={isObserver}
                            type="text"
                            value={data.name}
                            onChange={(e) => onChange('name', e.target.value)}
                            className="bg-[#0f0822] border border-blue-500/30 text-white text-sm rounded-xl w-full p-3 focus:ring-blue-500"
                            placeholder="Ayberk Arda"
                        />
                    </div>
                    <div>
                        <label className="block text-[10px] font-bold text-slate-400 uppercase mb-2">
                            Email
                        </label>
                        <input
                            disabled={isObserver}
                            type="email"
                            value={data.email}
                            onChange={(e) => onChange('email', e.target.value)}
                            className="bg-[#0f0822] border border-blue-500/30 text-white text-sm rounded-xl w-full p-3 focus:ring-blue-500"
                            placeholder="arda@test.com"
                        />
                    </div>
                </div>
                <div>
                    <label className="block text-[10px] font-bold text-slate-400 uppercase mb-2">
                        Password
                    </label>
                    <input
                        disabled={isObserver}
                        type="password"
                        value={data.password}
                        onChange={(e) => onChange('password', e.target.value)}
                        className="bg-[#0f0822] border border-blue-500/30 text-white text-sm rounded-xl w-full p-3 focus:ring-blue-500"
                        placeholder="••••••••"
                    />
                </div>
                <button
                    type="submit"
                    className="bg-blue-600 hover:bg-blue-500 text-white py-3 rounded-xl text-xs font-black transition shadow-lg shadow-blue-500/20 uppercase tracking-widest"
                >
                    Register
                </button>
            </form>
        </div>
    );
}
