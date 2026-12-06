<script setup lang="ts">
definePageMeta({
    layout: 'auth',
});

const { login, loading } = usePatientAuth();
const { refreshIdentity } = useSanctumAuth();
const client = useSanctumClient();
const notify = useNotify();

const loginMode = ref<'email' | 'cpf'>('email');
const cpfMethod = ref<'password' | 'whatsapp'>('password');
const whatsappOtpEnabled = ref(false);

const recoveryMode = ref(false);
const recoveryMethod = ref<'email' | 'whatsapp'>('email');
const recoveryIdentifier = ref('');
const recoveryCode = ref('');
const recoveryPassword = ref('');
const recoveryPasswordConfirmation = ref('');
const recoveryOtpSent = ref(false);
const recoveryEmailSent = ref(false);
const recoveryLoading = ref(false);

const email = ref('');
const cpf = ref('');
const password = ref('');
const phone = ref('');
const otpCode = ref('');
const otpSent = ref(false);
const otpLoading = ref(false);
const errorMessage = ref('');

function formatCpfInput(value: string | number): void {
    const digits = String(value).replace(/\D/g, '').slice(0, 11);
    cpf.value = digits
        .replace(/(\d{3})(\d)/, '$1.$2')
        .replace(/(\d{3})(\d)/, '$1.$2')
        .replace(/(\d{3})(\d{1,2})$/, '$1-$2');
}

function formatPhoneInput(value: string | number): void {
    const digits = String(value).replace(/\D/g, '').slice(0, 11);
    if (digits.length <= 10) {
        phone.value = digits.replace(/^(\d{2})(\d)/, '($1) $2').replace(/(\d{4})(\d)/, '$1-$2');
    } else {
        phone.value = digits.replace(/^(\d{2})(\d)/, '($1) $2').replace(/(\d{5})(\d)/, '$1-$2');
    }
}

function loginUsingWhatsApp(): void {
    if (!whatsappOtpEnabled.value) {
        return;
    }

    loginMode.value = 'cpf';
    cpfMethod.value = 'whatsapp';
}

function normalizePhoneWithDdi(raw: string): string {
    const digits = raw.replace(/\D/g, '');
    if (digits === '') return '';
    return digits.startsWith('55') && digits.length >= 12 ? digits : `55${digits}`;
}

onMounted(async () => {
    try {
        const res = await client<{ whatsapp_otp_enabled?: boolean }>('/auth/patient/options');
        whatsappOtpEnabled.value = Boolean(res?.whatsapp_otp_enabled);
    } catch {
        whatsappOtpEnabled.value = false;
    }
});

async function handleSubmit(): Promise<void> {
    errorMessage.value = '';
    try {
        const identifier = loginMode.value === 'cpf' ? cpf.value.trim() : email.value.trim();
        await login({
            email: identifier,
            password: password.value,
        });
        notify.success('Bem-vindo ao Portal do Paciente!');
        await navigateTo('/');
    } catch (error: unknown) {
        const message = error instanceof Error ? error.message : 'Não foi possível entrar.';
        errorMessage.value = message;
        notify.error(message);
    }
}

async function handleRequestOtp(): Promise<void> {
    errorMessage.value = '';
    otpLoading.value = true;
    try {
        await client('/auth/patient/otp/request', {
            method: 'POST',
            body: {
                cpf: cpf.value.trim(),
                phone: normalizePhoneWithDdi(phone.value),
                purpose: 'login',
            },
        });
        otpSent.value = true;
        notify.success('Código enviado para o seu WhatsApp!');
    } catch (error: unknown) {
        const err = error as { data?: { message?: string }; message?: string };
        const message = err.data?.message || err.message || 'Não foi possível enviar o código.';
        errorMessage.value = message;
        notify.error(message);
    } finally {
        otpLoading.value = false;
    }
}

async function handleLoginWithOtp(): Promise<void> {
    errorMessage.value = '';
    otpLoading.value = true;
    try {
        const res = await client<{ access_token?: string }>('/auth/patient/otp/login', {
            method: 'POST',
            body: {
                cpf: cpf.value.trim(),
                code: otpCode.value.trim(),
            },
        });

        if (res?.access_token) {
            const nuxtApp = useNuxtApp();
            const appConfig = useSanctumAppConfig();
            if (appConfig.tokenStorage?.set) {
                await appConfig.tokenStorage.set(nuxtApp, res.access_token);
            } else {
                const sanctumConfig = useSanctumConfig();
                const tokenCookie = useCookie<string | null>(sanctumConfig.token?.storageKey || 'sanctum.token.cookie');
                tokenCookie.value = res.access_token;
            }
        }

        await refreshIdentity();
        notify.success('Bem-vindo ao Portal do Paciente!');
        await navigateTo('/');
    } catch (error: unknown) {
        const err = error as { data?: { message?: string }; message?: string };
        const message = err.data?.message || err.message || 'Código inválido ou expirado.';
        errorMessage.value = message;
        notify.error(message);
    } finally {
        otpLoading.value = false;
    }
}

function openRecovery(): void {
    errorMessage.value = '';
    recoveryMode.value = true;
    recoveryMethod.value = loginMode.value === 'cpf' && whatsappOtpEnabled.value ? 'whatsapp' : 'email';
    recoveryIdentifier.value = loginMode.value === 'cpf' ? cpf.value : email.value;
    recoveryOtpSent.value = false;
    recoveryEmailSent.value = false;
    recoveryCode.value = '';
    recoveryPassword.value = '';
    recoveryPasswordConfirmation.value = '';
}

async function handleRecoveryEmail(): Promise<void> {
    errorMessage.value = '';
    recoveryLoading.value = true;
    try {
        await client('/auth/forgot-password', {
            method: 'POST',
            body: {
                identifier: recoveryIdentifier.value.trim(),
                channel: 'email',
            },
        });
        recoveryEmailSent.value = true;
        notify.success('Instruções enviadas para o seu e-mail!');
    } catch (error: unknown) {
        const err = error as { data?: { message?: string }; message?: string };
        const message = err.data?.message || err.message || 'Não foi possível enviar o e-mail de recuperação.';
        errorMessage.value = message;
        notify.error(message);
    } finally {
        recoveryLoading.value = false;
    }
}

async function handleRecoveryRequestOtp(): Promise<void> {
    errorMessage.value = '';
    recoveryLoading.value = true;
    try {
        await client('/auth/forgot-password', {
            method: 'POST',
            body: {
                identifier: recoveryIdentifier.value.trim(),
                phone: normalizePhoneWithDdi(phone.value),
                channel: 'whatsapp',
            },
        });
        recoveryOtpSent.value = true;
        notify.success('Código de recuperação enviado no WhatsApp!');
    } catch (error: unknown) {
        const err = error as { data?: { message?: string }; message?: string };
        const message = err.data?.message || err.message || 'Não foi possível enviar o código.';
        errorMessage.value = message;
        notify.error(message);
    } finally {
        recoveryLoading.value = false;
    }
}

async function handleRecoveryResetWhatsapp(): Promise<void> {
    errorMessage.value = '';
    recoveryLoading.value = true;
    try {
        await client('/auth/reset-password-whatsapp', {
            method: 'POST',
            body: {
                identifier: recoveryIdentifier.value.trim(),
                code: recoveryCode.value.trim(),
                password: recoveryPassword.value,
                password_confirmation: recoveryPasswordConfirmation.value,
            },
        });
        notify.success('Senha redefinida com sucesso! Faça login.');
        recoveryMode.value = false;
    } catch (error: unknown) {
        const err = error as { data?: { message?: string }; message?: string };
        const message = err.data?.message || err.message || 'Não foi possível redefinir a senha.';
        errorMessage.value = message;
        notify.error(message);
    } finally {
        recoveryLoading.value = false;
    }
}
</script>

<template>
    <UiCard class="p-6 sm:p-8">
        <div class="text-center mb-6">
            <div class="mx-auto w-11 h-11 rounded-xl bg-sky-600 text-white flex items-center justify-center mb-3">
                <Icon name="heroicons:heart" class="w-5 h-5" />
            </div>
            <h1 class="text-lg font-semibold text-slate-900">Portal do Paciente</h1>
            <p class="text-xs text-slate-500 mt-1">
                Acompanhe suas consultas, confirme horários e acesse seus documentos.
            </p>
        </div>

        <div v-if="!recoveryMode" class="grid grid-cols-2 gap-1.5 rounded-lg bg-slate-100 p-1 mb-5">
            <button
                type="button"
                class="rounded-md py-1.5 text-xs font-medium transition-colors"
                :class="
                    loginMode === 'email' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900'
                "
                @click="
                    loginMode = 'email';
                    errorMessage = '';
                "
            >
                E-mail
            </button>
            <button
                type="button"
                class="rounded-md py-1.5 text-xs font-medium transition-colors"
                :class="
                    loginMode === 'cpf' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900'
                "
                @click="
                    loginMode = 'cpf';
                    errorMessage = '';
                "
            >
                Entrar com CPF
            </button>
        </div>

        <div
            v-if="errorMessage"
            class="mb-4 rounded-lg bg-rose-50 border border-rose-200 px-3 py-2.5 text-xs text-rose-700 flex items-start gap-2"
        >
            <Icon name="heroicons:exclamation-circle" class="w-4 h-4 shrink-0 mt-0.5" />
            <span>{{ errorMessage }}</span>
        </div>

        <div v-if="recoveryMode" class="space-y-4">
            <div class="flex items-center justify-between">
                <h2 class="text-sm font-semibold text-slate-900">Recuperar senha</h2>
                <button
                    type="button"
                    class="text-xs text-sky-600 hover:text-sky-700 font-medium"
                    @click="
                        recoveryMode = false;
                        errorMessage = '';
                    "
                >
                    Voltar ao login
                </button>
            </div>

            <div class="flex gap-2">
                <button
                    type="button"
                    class="flex-1 rounded-md border px-2.5 py-1.5 text-xs font-medium transition-colors"
                    :class="
                        recoveryMethod === 'email'
                            ? 'border-sky-600 bg-sky-50 text-sky-700'
                            : 'border-slate-200 text-slate-600 hover:bg-slate-50'
                    "
                    @click="
                        recoveryMethod = 'email';
                        errorMessage = '';
                    "
                >
                    Por E-mail
                </button>
                <button
                    v-if="whatsappOtpEnabled"
                    type="button"
                    class="flex-1 rounded-md border px-2.5 py-1.5 text-xs font-medium transition-colors"
                    :class="
                        recoveryMethod === 'whatsapp'
                            ? 'border-sky-600 bg-sky-50 text-sky-700'
                            : 'border-slate-200 text-slate-600 hover:bg-slate-50'
                    "
                    @click="
                        recoveryMethod = 'whatsapp';
                        errorMessage = '';
                    "
                >
                    Por WhatsApp
                </button>
            </div>

            <form v-if="recoveryMethod === 'email'" class="space-y-4" @submit.prevent="handleRecoveryEmail">
                <UiInput
                    v-model="recoveryIdentifier"
                    label="E-mail cadastrado"
                    type="email"
                    placeholder="seu.email@exemplo.com"
                    icon="heroicons:envelope"
                    required
                />

                <div
                    v-if="recoveryEmailSent"
                    class="rounded-lg bg-emerald-50 border border-emerald-200 px-3 py-2 text-xs text-emerald-700"
                >
                    Se o e-mail estiver cadastrado, enviamos as instruções de recuperação.
                </div>

                <UiButton type="submit" class="w-full" :loading="recoveryLoading" icon="heroicons:paper-airplane">
                    Enviar instruções por e-mail
                </UiButton>
            </form>

            <div v-else class="space-y-4">
                <form v-if="!recoveryOtpSent" class="space-y-4" @submit.prevent="handleRecoveryRequestOtp">
                    <UiInput
                        v-model="recoveryIdentifier"
                        label="CPF ou E-mail"
                        type="text"
                        placeholder="000.000.000-00 ou seu.email@exemplo.com"
                        icon="heroicons:identification"
                        required
                    />

                    <div>
                        <label class="mb-1.5 block text-xs font-medium text-slate-700">
                            Confirme seu WhatsApp cadastrado
                        </label>
                        <div class="flex gap-2">
                            <select
                                disabled
                                aria-label="Código do país"
                                class="h-10 w-20 shrink-0 rounded-lg border border-slate-200 bg-slate-100 px-2.5 text-sm text-slate-600 cursor-not-allowed"
                            >
                                <option value="55">+55</option>
                            </select>
                            <div class="flex-1">
                                <UiInput
                                    :model-value="phone"
                                    type="tel"
                                    maxlength="15"
                                    placeholder="(41) 99999-8888"
                                    icon="heroicons:phone"
                                    required
                                    @update:model-value="formatPhoneInput"
                                />
                            </div>
                        </div>
                    </div>

                    <UiButton
                        type="submit"
                        class="w-full"
                        :loading="recoveryLoading"
                        icon="heroicons:chat-bubble-left-ellipsis"
                    >
                        Enviar código no WhatsApp
                    </UiButton>
                </form>

                <form v-else class="space-y-4" @submit.prevent="handleRecoveryResetWhatsapp">
                    <UiInput
                        v-model="recoveryCode"
                        label="Código de 6 dígitos"
                        type="text"
                        maxlength="6"
                        placeholder="000000"
                        icon="heroicons:key"
                        required
                    />

                    <UiInput
                        v-model="recoveryPassword"
                        label="Nova senha"
                        type="password"
                        placeholder="••••••••"
                        icon="heroicons:lock-closed"
                        required
                    />

                    <UiInput
                        v-model="recoveryPasswordConfirmation"
                        label="Confirmar nova senha"
                        type="password"
                        placeholder="••••••••"
                        icon="heroicons:lock-closed"
                        required
                    />

                    <UiButton type="submit" class="w-full" :loading="recoveryLoading" icon="heroicons:check">
                        Redefinir senha
                    </UiButton>
                </form>
            </div>
        </div>

        <form v-else-if="loginMode === 'email'" class="space-y-4" @submit.prevent="handleSubmit">
            <UiInput
                v-model="email"
                label="E-mail"
                type="email"
                placeholder="seu.email@exemplo.com"
                autocomplete="email"
                icon="heroicons:envelope"
                required
            />

            <UiInput
                v-model="password"
                label="Senha"
                type="password"
                placeholder="••••••••"
                autocomplete="current-password"
                icon="heroicons:lock-closed"
                required
            />

            <UiButton type="submit" class="w-full" :loading="loading" icon="heroicons:arrow-right-end-on-rectangle">
                Entrar no portal
            </UiButton>

            <UiButton
                v-if="whatsappOtpEnabled"
                type="button"
                variant="success"
                class="w-full"
                :loading="loading"
                icon="tabler:brand-whatsapp"
                @click.prevent="loginUsingWhatsApp"
            >
                Entrar com WhatsApp
            </UiButton>

            <button
                type="button"
                class="w-full text-center text-xs text-sky-600 hover:text-sky-700 font-medium"
                @click="openRecovery"
            >
                Esqueci minha senha
            </button>
        </form>

        <div v-else class="space-y-4">
            <UiInput
                :model-value="cpf"
                label="CPF"
                type="text"
                maxlength="14"
                placeholder="000.000.000-00"
                icon="heroicons:identification"
                required
                @update:model-value="formatCpfInput"
            />

            <div class="flex gap-2">
                <button
                    type="button"
                    class="flex-1 rounded-md border px-2.5 py-1.5 text-xs font-medium transition-colors"
                    :class="
                        cpfMethod === 'password'
                            ? 'border-sky-600 bg-sky-50 text-sky-700'
                            : 'border-slate-200 text-slate-600 hover:bg-slate-50'
                    "
                    @click="
                        cpfMethod = 'password';
                        errorMessage = '';
                    "
                >
                    Usar senha
                </button>
                <button
                    v-if="whatsappOtpEnabled"
                    type="button"
                    class="flex-1 rounded-md border px-2.5 py-1.5 text-xs font-medium transition-colors"
                    :class="
                        cpfMethod === 'whatsapp'
                            ? 'border-sky-600 bg-sky-50 text-sky-700'
                            : 'border-slate-200 text-slate-600 hover:bg-slate-50'
                    "
                    @click="
                        cpfMethod = 'whatsapp';
                        errorMessage = '';
                    "
                >
                    Código no WhatsApp
                </button>
            </div>

            <form v-if="cpfMethod === 'password'" class="space-y-4" @submit.prevent="handleSubmit">
                <UiInput
                    v-model="password"
                    label="Senha"
                    type="password"
                    placeholder="••••••••"
                    autocomplete="current-password"
                    icon="heroicons:lock-closed"
                    required
                />

                <UiButton type="submit" class="w-full" :loading="loading" icon="heroicons:arrow-right-end-on-rectangle">
                    Entrar no portal
                </UiButton>
            </form>

            <div v-else class="space-y-4">
                <form v-if="!otpSent" class="space-y-4" @submit.prevent="handleRequestOtp">
                    <div>
                        <label class="mb-1.5 block text-xs font-medium text-slate-700">
                            Confirme seu WhatsApp cadastrado
                        </label>
                        <div class="flex gap-2">
                            <select
                                disabled
                                aria-label="Código do país"
                                class="h-10 w-20 shrink-0 rounded-lg border border-slate-200 bg-slate-100 px-2.5 text-sm text-slate-600 cursor-not-allowed"
                            >
                                <option value="55">+55</option>
                            </select>
                            <div class="flex-1">
                                <UiInput
                                    :model-value="phone"
                                    type="tel"
                                    maxlength="15"
                                    placeholder="(41) 99999-8888"
                                    icon="heroicons:phone"
                                    required
                                    @update:model-value="formatPhoneInput"
                                />
                            </div>
                        </div>
                    </div>

                    <UiButton
                        type="submit"
                        variant="success"
                        class="w-full"
                        :loading="otpLoading"
                        icon="tabler:brand-whatsapp"
                    >
                        Receber código no WhatsApp
                    </UiButton>
                </form>

                <form v-else class="space-y-4" @submit.prevent="handleLoginWithOtp">
                    <UiInput
                        v-model="otpCode"
                        label="Código de 6 dígitos"
                        type="text"
                        placeholder="000000"
                        maxlength="6"
                        icon="heroicons:key"
                        required
                    />

                    <UiButton
                        type="submit"
                        class="w-full"
                        :loading="otpLoading"
                        icon="heroicons:arrow-right-end-on-rectangle"
                    >
                        Entrar com código
                    </UiButton>

                    <button
                        type="button"
                        class="w-full text-center text-xs text-slate-500 hover:text-slate-700"
                        @click="
                            otpSent = false;
                            otpCode = '';
                        "
                    >
                        Reenviar ou alterar telefone
                    </button>
                </form>
            </div>
        </div>

        <p class="mt-5 text-center text-[11px] text-slate-400">
            Acesso exclusivo para pacientes cadastrados na clínica.
        </p>
    </UiCard>
</template>
