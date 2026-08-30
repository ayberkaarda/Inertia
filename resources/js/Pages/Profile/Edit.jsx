import SidebarHeaderLayout from '@/Layouts/SidebarHeaderLayout';
import { router } from '@inertiajs/react';
import { Head, usePage } from '@inertiajs/react';
import { useRef, useState, useEffect } from 'react';
import axios from 'axios';
import { useTranslation } from 'react-i18next';
import DeleteUserForm from './Partials/DeleteUserForm';
import UpdatePasswordForm from './Partials/UpdatePasswordForm';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm';

export default function Edit({ auth, mustVerifyEmail, status, timezones }) {
    const { t } = useTranslation();
    // usePage üzerinden güncel kullanıcı verisini alıyoruz
    const user = usePage().props.auth.user;
    const fileInputRef = useRef(null);

    // Avatar yolunu belirleyen yardımcı fonksiyon
    const getAvatarPath = (currentUser) => {
        if (currentUser.avatar) {
            return currentUser.avatar.startsWith('http')
                ? currentUser.avatar
                : `/storage/${currentUser.avatar}`;
        }
        return `https://ui-avatars.com/api/?name=${encodeURIComponent(currentUser.name)}&background=8b5cf6&color=fff&bold=true`;
    };

    const [avatarPreview, setAvatarPreview] = useState(getAvatarPath(user));
    // Holds a status *kind* ('' | 'invalidType' | 'tooLarge' | 'loading' | 'success' | 'failed')
    // rather than the rendered text itself, so the displayed message can be
    // translated without breaking the kind checks below.
    const [uploadStatus, setUploadStatus] = useState('');
    // Raw server-provided error message (untranslated - it comes from the
    // backend), used only for the 'failed' kind when the server sent one.
    const [uploadErrorMessage, setUploadErrorMessage] = useState('');

    // KRİTİK: Backend'den gelen user verisi değiştiğinde (router.reload sonrası) önizlemeyi tazele
    useEffect(() => {
        setAvatarPreview(getAvatarPath(user));
    }, [user.avatar, user.name]);

    const handleImageClick = () => {
        fileInputRef.current.click();
    };

    const handleFileChange = (e) => {
        const file = e.target.files[0];
        if (!file) return;

        // Dosya Türü Kontrolü
        const allowedTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/jpg'];
        if (!allowedTypes.includes(file.type)) {
            setUploadStatus('invalidType');
            return;
        }

        // Dosya Boyutu Kontrolü (Max 2MB)
        if (file.size > 2 * 1024 * 1024) {
            setUploadStatus('tooLarge');
            return;
        }

        // Seçildiği anda geçici önizleme oluştur
        setAvatarPreview(URL.createObjectURL(file));
        setUploadStatus('loading');

        const formData = new FormData();
        formData.append('avatar', file);

        axios
            .post('/user/avatar', formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            })
            .then((response) => {
                setUploadStatus('success');

                // Inertia'yı sayfadaki 'auth' verisini (kullanıcıyı) güncellemesi için zorla
                router.reload({ only: ['auth'] });

                setTimeout(() => setUploadStatus(''), 3000);
            })
            .catch((error) => {
                console.error('Upload error:', error);
                // Server-supplied validation messages are left as-is (not translated).
                setUploadErrorMessage(error.response?.data?.message || '');
                setUploadStatus('failed');
                // Hata durumunda önizlemeyi eski haline getir
                setAvatarPreview(getAvatarPath(user));
            });
    };

    const uploadStatusText = {
        invalidType: t('profile:edit.uploadStatus.invalidType'),
        tooLarge: t('profile:edit.uploadStatus.tooLarge'),
        loading: t('profile:edit.uploadStatus.loading'),
        success: t('profile:edit.uploadStatus.success'),
        failed: uploadErrorMessage || t('profile:edit.uploadStatus.failed'),
    }[uploadStatus];
    const uploadStatusIsError =
        uploadStatus === 'invalidType' || uploadStatus === 'tooLarge' || uploadStatus === 'failed';
    return (
        <SidebarHeaderLayout auth={auth} pageTitle={t('profile:edit.pageTitle')}>
            <Head title={t('profile:edit.headTitle')} />

            <div className="flex flex-col gap-6 pb-10 max-w-5xl mx-auto">
                {/* 📌 AVATAR YÜKLEME KARTI */}
                <div className="bg-[#160d33]/90 backdrop-blur-xl border border-purple-500/20 shadow-2xl rounded-3xl p-8 flex flex-col sm:flex-row items-center gap-8 relative overflow-hidden">
                    {/* Arka plan parlama efekti */}
                    <div className="absolute top-0 right-0 -mt-10 -mr-10 w-64 h-64 bg-purple-600/10 blur-[80px] rounded-full pointer-events-none"></div>

                    {/* Tıklanabilir Yuvarlak Fotoğraf Alanı */}
                    <div
                        className="relative w-32 h-32 rounded-full cursor-pointer group overflow-hidden border-4 border-[#2a1354] hover:border-purple-500 transition-colors shadow-[0_0_20px_rgba(168,85,247,0.3)] shrink-0 z-10"
                        onClick={handleImageClick}
                    >
                        <img
                            src={avatarPreview}
                            alt={t('profile:edit.avatarUpload.photoAlt')}
                            className="w-full h-full object-cover"
                        />

                        {/* Hover efekti ile çıkan kamera simgesi */}
                        <div
                            className={`absolute inset-0 bg-[#0f0822]/70 flex items-center justify-center transition-opacity backdrop-blur-xs ${uploadStatus === 'loading' ? 'opacity-100' : 'opacity-0 group-hover:opacity-100'}`}
                        >
                            <span className="text-purple-300 text-sm font-bold tracking-widest uppercase text-center px-2">
                                {uploadStatus === 'loading'
                                    ? t('profile:edit.avatarUpload.changing')
                                    : t('profile:edit.avatarUpload.change')}
                            </span>
                        </div>
                    </div>

                    {/* Gerçek dosya seçici (Ekranda görünmez) */}
                    <input
                        type="file"
                        ref={fileInputRef}
                        onChange={handleFileChange}
                        className="hidden"
                        accept="image/jpeg, image/png, image/webp"
                    />

                    {/* Bilgi ve Durum Mesajları */}
                    <div className="text-center sm:text-left z-10 flex-1">
                        <h3 className="text-2xl font-black text-white tracking-wide">
                            {t('profile:edit.avatarUpload.heading')}
                        </h3>
                        <p className="mt-2 text-sm text-slate-400 font-medium">
                            {t('profile:edit.avatarUpload.helpText')} <br />
                            <span className="text-[10px] uppercase tracking-widest text-slate-500 font-bold">
                                {t('profile:edit.avatarUpload.maxSizeNote')}
                            </span>
                        </p>

                        {/* Başarı/Hata Bildirimi */}
                        <div className="h-6 mt-3">
                            {uploadStatus && (
                                <p
                                    className={`text-sm font-bold tracking-wide transition-all ${uploadStatusIsError ? 'text-red-400' : 'text-emerald-400'}`}
                                >
                                    {uploadStatusText}
                                </p>
                            )}
                        </div>
                    </div>
                </div>

                {/* 📌 PROFILE INFORMATION KARTI */}
                <div className="bg-[#160d33]/90 backdrop-blur-xl border border-purple-500/20 shadow-2xl rounded-3xl p-8 relative overflow-hidden">
                    <UpdateProfileInformationForm
                        mustVerifyEmail={mustVerifyEmail}
                        status={status}
                        timezones={timezones}
                        className="max-w-xl"
                    />
                </div>

                {/* 📌 UPDATE PASSWORD KARTI */}
                <div className="bg-[#160d33]/90 backdrop-blur-xl border border-purple-500/20 shadow-2xl rounded-3xl p-8 relative overflow-hidden">
                    <UpdatePasswordForm className="max-w-xl" />
                </div>

                {/* 📌 DELETE ACCOUNT KARTI */}
                <div className="bg-[#160d33]/90 backdrop-blur-xl border border-red-500/20 shadow-2xl rounded-3xl p-8 relative overflow-hidden">
                    <div className="absolute top-0 right-0 w-64 h-64 bg-red-600/5 blur-[80px] rounded-full pointer-events-none"></div>
                    <DeleteUserForm className="max-w-xl relative z-10" />
                </div>
            </div>
        </SidebarHeaderLayout>
    );
}
