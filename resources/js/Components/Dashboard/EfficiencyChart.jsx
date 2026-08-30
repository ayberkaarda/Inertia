import {
    AreaChart,
    Area,
    XAxis,
    YAxis,
    Tooltip,
    ResponsiveContainer,
    CartesianGrid,
} from 'recharts';
import { useTranslation } from 'react-i18next';

export default function EfficiencyChart({ data }) {
    const { t } = useTranslation();
    return (
        /* Verimlilik Grafiği */
        <div className="lg:col-span-2 bg-[#160d33]/80 backdrop-blur-xl p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-purple-500/20 min-h-[250px] sm:min-h-[350px] flex flex-col">
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center mb-4 sm:mb-6 gap-3 sm:gap-0">
                <div>
                    <h3 className="text-white font-black text-base sm:text-lg">
                        {t('dashboard:efficiencyChart.title')}
                    </h3>
                    <p className="text-slate-500 text-[9px] sm:text-[10px] font-bold uppercase tracking-wider">
                        {t('dashboard:efficiencyChart.subtitle')}
                    </p>
                </div>
                <div className="flex gap-3 sm:gap-4">
                    <div className="flex items-center gap-1.5 sm:gap-2">
                        <span className="w-2 h-2 rounded-full bg-purple-500"></span>
                        <span className="text-[8px] sm:text-[9px] text-slate-400 font-bold uppercase">
                            {t('dashboard:efficiencyChart.legend.estimated')}
                        </span>
                    </div>
                    <div className="flex items-center gap-1.5 sm:gap-2">
                        <span className="w-2 h-2 rounded-full bg-pink-500"></span>
                        <span className="text-[8px] sm:text-[9px] text-slate-400 font-bold uppercase">
                            {t('dashboard:efficiencyChart.legend.completed')}
                        </span>
                    </div>
                </div>
            </div>
            <div className="w-full h-[180px] sm:h-[250px] flex-1">
                <ResponsiveContainer width="100%" height="100%">
                    <AreaChart data={data} margin={{ top: 0, right: 0, left: -25, bottom: 0 }}>
                        <defs>
                            <linearGradient id="colorE" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="5%" stopColor="#8b5cf6" stopOpacity={0.3} />
                                <stop offset="95%" stopColor="#8b5cf6" stopOpacity={0} />
                            </linearGradient>
                            <linearGradient id="colorA" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="5%" stopColor="#d946ef" stopOpacity={0.3} />
                                <stop offset="95%" stopColor="#d946ef" stopOpacity={0} />
                            </linearGradient>
                        </defs>
                        <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#ffffff05" />
                        <XAxis dataKey="month" hide />
                        <YAxis
                            axisLine={false}
                            tickLine={false}
                            tick={{ fill: '#475569', fontSize: 10 }}
                        />
                        <Tooltip
                            contentStyle={{
                                backgroundColor: '#130b29',
                                border: 'none',
                                borderRadius: '12px',
                                fontSize: '12px',
                            }}
                        />
                        <Area
                            type="monotone"
                            dataKey="estimated"
                            stroke="#8b5cf6"
                            strokeWidth={3}
                            fill="url(#colorE)"
                        />
                        <Area
                            type="monotone"
                            dataKey="completed"
                            stroke="#d946ef"
                            strokeWidth={3}
                            fill="url(#colorA)"
                        />
                    </AreaChart>
                </ResponsiveContainer>
            </div>
        </div>
    );
}
