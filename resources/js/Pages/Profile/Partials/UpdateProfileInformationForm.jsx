import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import { Transition } from '@headlessui/react';
import { browserTimeZone } from '@/utils/datetime';
import { Link, useForm, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

export default function UpdateProfileInformation({
    mustVerifyEmail,
    status,
    timezones = [],
    className = '',
}) {
    const { t } = useTranslation();
    const user = usePage().props.auth.user;

    const { data, setData, patch, errors, processing, recentlySuccessful } = useForm({
        name: user.name,
        email: user.email,
        // Boş string = tercih yok; sunucuda null olarak kaydedilir.
        timezone: user.timezone ?? '',
    });

    const submit = (e) => {
        e.preventDefault();

        patch(route('profile.update'));
    };

    return (
        <section className={className}>
            <header>
                <h2 className="text-xl font-black text-white tracking-wide">
                    {t('profile:updateProfileInformation.heading')}
                </h2>

                <p className="mt-1 text-sm text-slate-400 font-medium">
                    {t('profile:updateProfileInformation.description')}
                </p>
            </header>

            <form onSubmit={submit} className="mt-6 space-y-6">
                <div>
                    <InputLabel
                        htmlFor="name"
                        value={t('profile:updateProfileInformation.nameLabel')}
                    />

                    <TextInput
                        id="name"
                        className="mt-1 block w-full"
                        value={data.name}
                        onChange={(e) => setData('name', e.target.value)}
                        required
                        isFocused
                        autoComplete="name"
                    />

                    <InputError className="mt-2" message={errors.name} />
                </div>

                <div>
                    <InputLabel
                        htmlFor="email"
                        value={t('profile:updateProfileInformation.emailLabel')}
                    />

                    <TextInput
                        id="email"
                        type="email"
                        className="mt-1 block w-full"
                        value={data.email}
                        onChange={(e) => setData('email', e.target.value)}
                        required
                        autoComplete="username"
                    />

                    <InputError className="mt-2" message={errors.email} />
                </div>

                <div>
                    <InputLabel
                        htmlFor="timezone"
                        value={t('profile:updateProfileInformation.timezoneLabel')}
                    />

                    <select
                        id="timezone"
                        value={data.timezone}
                        onChange={(e) => setData('timezone', e.target.value)}
                        className="mt-1 block w-full bg-[#0f0822] border-purple-500/30 text-slate-200 focus:border-purple-500 focus:ring-purple-500/20 rounded-xl shadow-inner"
                    >
                        <option value="">
                            {t('profile:updateProfileInformation.timezoneAutomatic', {
                                timezone: browserTimeZone(),
                            })}
                        </option>
                        {timezones.map((timezone) => (
                            <option key={timezone} value={timezone}>
                                {timezone}
                            </option>
                        ))}
                    </select>

                    <p className="mt-2 text-sm text-slate-400 font-medium">
                        {t('profile:updateProfileInformation.timezoneHelp')}
                    </p>

                    <InputError className="mt-2" message={errors.timezone} />
                </div>

                {mustVerifyEmail && user.email_verified_at === null && (
                    <div>
                        <p className="mt-2 text-sm text-slate-300">
                            {t('profile:updateProfileInformation.unverified')}
                            <Link
                                href={route('verification.send')}
                                method="post"
                                as="button"
                                className="rounded-md text-sm text-purple-400 underline hover:text-purple-300 focus:outline-hidden focus:ring-2 focus:ring-purple-500 focus:ring-offset-2 focus:ring-offset-[#160d33] ml-1 transition-colors"
                            >
                                {t('profile:updateProfileInformation.resendVerification')}
                            </Link>
                        </p>

                        {status === 'verification-link-sent' && (
                            <div className="mt-2 text-sm font-medium text-emerald-400">
                                {t('profile:updateProfileInformation.verificationSent')}
                            </div>
                        )}
                    </div>
                )}

                <div className="flex items-center gap-4">
                    <PrimaryButton disabled={processing}>{t('common:actions.save')}</PrimaryButton>

                    <Transition
                        show={recentlySuccessful}
                        enter="transition ease-in-out duration-300"
                        enterFrom="opacity-0 translate-y-2"
                        leave="transition ease-in-out duration-300"
                        leaveTo="opacity-0 translate-y-2"
                    >
                        <p className="text-sm font-bold text-emerald-400 drop-shadow-[0_0_5px_rgba(52,211,153,0.5)]">
                            {t('profile:shared.saved')}
                        </p>
                    </Transition>
                </div>
            </form>
        </section>
    );
}
