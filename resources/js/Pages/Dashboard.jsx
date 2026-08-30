import SidebarHeader from '@/Layouts/SidebarHeaderLayout';
import { Head, router } from '@inertiajs/react';
import { useState, useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import axios from 'axios';
import StatsGrid from '@/Components/Dashboard/StatsGrid';
import EfficiencyChart from '@/Components/Dashboard/EfficiencyChart';
import SynergyGauge from '@/Components/Dashboard/SynergyGauge';
import ActiveLogsPanel from '@/Components/Dashboard/ActiveLogsPanel';
import SmartSuggestionPanel from '@/Components/Dashboard/SmartSuggestionPanel';
import BottleneckAlertPanel from '@/Components/Dashboard/BottleneckAlertPanel';

export default function Dashboard({ auth }) {
    const { t } = useTranslation();
    const [activeTab, setActiveTab] = useState('sprints');
    const [aiSuggestion, setAiSuggestion] = useState(null);

    const [stats, setStats] = useState({
        skill_match_rate: 0,
        avg_complexity: '0',
        bottleneck_alerts: 0,
        global_synergy: 0,
        efficiency_data: [],
        skill_balance: '0/10',
        tasks: [],
        active_sprints_list: [],
        active_sprints: 0,
    });

    const fetchDashboardStats = () => {
        axios
            // Sürümlenmiş JSON API. Yanıt gövdesi API Resource zarfı
            // kullanır: yük `data` anahtarının altındadır.
            .get('/api/v1/dashboard')
            .then((response) => {
                setStats((prev) => ({ ...prev, ...response.data.data }));
            })
            .catch((error) => console.error('Sync Error:', error));
    };

    useEffect(() => {
        fetchDashboardStats();

        if (window.Echo) {
            const channel = window.Echo.channel('sprints').listen('SprintUpdated', () => {
                console.log('Dashboard: Data Synchronization Triggered.');
                fetchDashboardStats();
            });
            return () => window.Echo.leaveChannel('sprints');
        }
    }, []);

    useEffect(() => {
        if (stats.tasks?.length > 0) {
            const suitableTask = stats.tasks.find(
                (task) =>
                    !task.is_completed && task.complexity_level >= 5 && task.complexity_level <= 8,
            );
            if (suitableTask) {
                setAiSuggestion({
                    id: suitableTask.id,
                    message: t('dashboard:suggestion.neuralMatch', { title: suitableTask.title }),
                });
            } else {
                setAiSuggestion(null);
            }
        }
    }, [stats.tasks, t]);

    const goToSprints = () => router.visit(route('sprints.index'));

    return (
        <SidebarHeader auth={auth} pageTitle={t('dashboard:page.title')}>
            <Head title={t('dashboard:page.headTitle')} />

            <div className="flex flex-col gap-4 sm:gap-6 pb-6 sm:pb-10 px-1 sm:px-0">
                {/* 📌 STATS GRID (Top) */}
                <StatsGrid
                    matchRate={stats.skill_match_rate}
                    activeSprints={stats.active_sprints}
                    bottleneckAlerts={stats.bottleneck_alerts}
                    skillBalance={stats.skill_balance}
                    onActiveSprintsClick={goToSprints}
                />

                {/* 📊 MID SECTION (Chart & Gauge) */}
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-4 sm:gap-6">
                    <EfficiencyChart data={stats.efficiency_data} />
                    <SynergyGauge value={stats.global_synergy} />
                </div>

                {/* 📝 TABBED LOG AREA (Sprints & Tasks) & SIDE PANEL */}
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-4 sm:gap-6">
                    <ActiveLogsPanel
                        activeTab={activeTab}
                        onTabChange={setActiveTab}
                        sprints={stats.active_sprints_list}
                        tasks={stats.tasks}
                    />

                    {/* 💡 SIDE PANEL (AI & Alerts) */}
                    <div className="flex flex-col gap-4 sm:gap-6">
                        <SmartSuggestionPanel
                            suggestion={aiSuggestion}
                            onSuggestionClick={goToSprints}
                        />
                        <BottleneckAlertPanel bottleneckAlerts={stats.bottleneck_alerts} />
                    </div>
                </div>
            </div>
        </SidebarHeader>
    );
}
