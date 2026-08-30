import DangerButton from '@/Components/DangerButton';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import { useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

export default function DeleteUserForm({ className = '' }) {
    const { t } = useTranslation();
    const [confirmingUserDeletion, setConfirmingUserDeletion] = useState(false);
    const passwordInput = useRef();

    const {
        data,
        setData,
        delete: destroy,
        processing,
        reset,
        errors,
        clearErrors,
    } = useForm({
        password: '',
    });

    const confirmUserDeletion = () => {
        setConfirmingUserDeletion(true);
    };

    const deleteUser = (e) => {
        e.preventDefault();

        destroy(route('profile.destroy'), {
            preserveScroll: true,
            onSuccess: () => closeModal(),
            onError: () => passwordInput.current.focus(),
            onFinish: () => reset(),
        });
    };

    const closeModal = () => {
        setConfirmingUserDeletion(false);

        clearErrors();
        reset();
    };

    return (
        <section className={`space-y-6 ${className}`}>
            <header>
                <h2 className="text-xl font-black text-white tracking-wide">
                    {t('profile:deleteAccount.heading')}
                </h2>

                <p className="mt-1 text-sm text-slate-400 font-medium">
                    {t('profile:deleteAccount.description')}
                </p>
            </header>

            {/* Kırmızı Neon Efektli Tehlike Butonu */}
            <DangerButton
                onClick={confirmUserDeletion}
                className="shadow-[0_0_15px_rgba(239,68,68,0.2)] hover:shadow-[0_0_25px_rgba(239,68,68,0.4)] transition-all"
            >
                {t('profile:deleteAccount.button')}
            </DangerButton>

            <Modal show={confirmingUserDeletion} onClose={closeModal}>
                {/* Modal İçeriğini de Karanlık Temaya Uyarlıyoruz */}
                <form onSubmit={deleteUser} className="p-6 bg-[#160d33] border border-red-500/20">
                    <h2 className="text-xl font-black text-white tracking-wide">
                        {t('profile:deleteAccount.modalHeading')}
                    </h2>

                    <p className="mt-2 text-sm text-slate-400 font-medium">
                        {t('profile:deleteAccount.modalDescription')}
                    </p>

                    <div className="mt-6">
                        <InputLabel
                            htmlFor="password"
                            value={t('profile:deleteAccount.passwordLabel')}
                            className="sr-only"
                        />

                        <TextInput
                            id="password"
                            type="password"
                            name="password"
                            ref={passwordInput}
                            value={data.password}
                            onChange={(e) => setData('password', e.target.value)}
                            className="mt-1 block w-3/4"
                            isFocused
                            placeholder={t('profile:deleteAccount.passwordLabel')}
                        />

                        <InputError message={errors.password} className="mt-2" />
                    </div>

                    <div className="mt-6 flex justify-end">
                        {/* İptal Butonu */}
                        <SecondaryButton
                            onClick={closeModal}
                            className="bg-transparent border-slate-600 text-slate-300 hover:bg-white/5 transition-colors"
                        >
                            {t('common:actions.cancel')}
                        </SecondaryButton>

                        <DangerButton
                            className="ms-3 shadow-[0_0_15px_rgba(239,68,68,0.2)] hover:shadow-[0_0_25px_rgba(239,68,68,0.4)] transition-all"
                            disabled={processing}
                        >
                            {t('profile:deleteAccount.button')}
                        </DangerButton>
                    </div>
                </form>
            </Modal>
        </section>
    );
}
