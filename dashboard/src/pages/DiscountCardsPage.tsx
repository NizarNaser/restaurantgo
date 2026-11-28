import { useEffect, useState } from 'react';
import { Plus, Loader2, Trash2, CreditCard, Send, QrCode, MessageSquare, Mail, CheckCircle2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { QRCodeSVG } from 'qrcode.react';
import api from '../api/axios';
import Modal from '../components/Modal';
import { COUNTRY_CODES, countryName } from '../lib/countryName';

interface DiscountCardRecord {
  id: number;
  card_number: string;
  customer_name: string;
  customer_birth_date: string | null;
  customer_phone: string | null;
  customer_email: string | null;
  discount_percentage: string;
  accumulated_balance: string;
  is_active: boolean;
  delivery_channel: 'sms' | 'email' | null;
  card_sent_at: string | null;
  card_url: string | null;
  status: 'draft' | 'confirmed';
  card_type: CardType;
  customer_country: string | null;
  customer_locale: string | null;
  latest_sms_log?: { status: 'queued' | 'sent' | 'failed'; error: string | null; created_at: string } | null;
}

interface CardOptions {
  default_country: string | null;
  locales: string[];
  default_locale: string;
}

interface SendResult {
  delivered?: boolean;
  delivery_error?: string;
  already_confirmed?: boolean;
}

type DeliveryChannel = 'sms' | 'email';
type CardType = 'bonus' | 'direct';

const EMPTY_FORM = {
  customer_phone: '', customer_country: '', customer_name: '', customer_birth_date: '', customer_email: '',
  customer_locale: '', delivery_channel: 'sms' as DeliveryChannel, card_type: 'bonus' as CardType, card_number: '', discount_percentage: '',
};

export default function DiscountCardsPage() {
  const { t, i18n } = useTranslation();
  const [cards, setCards] = useState<DiscountCardRecord[]>([]);
  const [loading, setLoading] = useState(true);
  const [modalOpen, setModalOpen] = useState(false);
  const [form, setForm] = useState(EMPTY_FORM);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState<{ ok: boolean; text: string } | null>(null);
  const [resendingId, setResendingId] = useState<number | null>(null);
  const [barcodeCard, setBarcodeCard] = useState<DiscountCardRecord | null>(null);
  const [reviewCard, setReviewCard] = useState<DiscountCardRecord | null>(null);
  const [confirmingId, setConfirmingId] = useState<number | null>(null);
  const [options, setOptions] = useState<CardOptions>({ default_country: null, locales: [], default_locale: 'en' });

  const fetchAll = async () => {
    const res = await api.get<DiscountCardRecord[]>('/discount-cards');
    setCards(res.data);
    setLoading(false);
  };

  useEffect(() => {
    fetchAll();
    api.get<CardOptions>('/discount-cards/options').then((res) => setOptions(res.data)).catch(() => {});
  }, []);

  const openRegister = () => {
    setForm({ ...EMPTY_FORM, customer_country: options.default_country ?? '' });
    setError('');
    setModalOpen(true);
  };

  const sortedCountries = COUNTRY_CODES
    .map((code) => ({ code, name: countryName(code, i18n.language) }))
    .sort((a, b) => a.name.localeCompare(b.name, i18n.language));

  const languageName = (code: string) => {
    try {
      return new Intl.DisplayNames([i18n.language], { type: 'language' }).of(code) ?? code;
    } catch {
      return code;
    }
  };

  const handleAdd = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    setError('');
    setNotice(null);
    try {
      // Saved as a draft — nothing is sent until staff confirm in the review step.
      const res = await api.post<DiscountCardRecord>('/discount-cards', {
        ...form,
        customer_country: form.customer_country || undefined,
        customer_locale: form.customer_locale || undefined,
        customer_birth_date: form.customer_birth_date || undefined,
        customer_email: form.customer_email || undefined,
        card_number: form.card_number || undefined,
        discount_percentage: Number(form.discount_percentage),
      });
      setForm(EMPTY_FORM);
      setModalOpen(false);
      setReviewCard(res.data);
      await fetchAll();
    } catch (err: any) {
      setError(err.response?.data?.message || t('discountCards.registerFailed'));
    } finally {
      setSaving(false);
    }
  };

  const handleConfirm = async (card: DiscountCardRecord) => {
    setConfirmingId(card.id);
    setNotice(null);
    try {
      const res = await api.post<SendResult>(`/discount-cards/${card.id}/confirm`);
      if (res.data.already_confirmed) {
        setNotice({ ok: true, text: t('discountCards.alreadyConfirmed') });
      } else {
        setNotice(res.data.delivered
          ? { ok: true, text: t('discountCards.sentToCustomer') }
          : { ok: false, text: t('discountCards.savedButNotSent', { error: res.data.delivery_error ?? '' }) });
      }
      setReviewCard(null);
      await fetchAll();
    } catch (err: any) {
      setNotice({ ok: false, text: err.response?.data?.message || t('discountCards.resendFailed') });
      setReviewCard(null);
    } finally {
      setConfirmingId(null);
    }
  };

  const handleResend = async (card: DiscountCardRecord) => {
    setResendingId(card.id);
    setNotice(null);
    try {
      await api.post(`/discount-cards/${card.id}/resend`);
      setNotice({ ok: true, text: t('discountCards.resent') });
      await fetchAll();
    } catch (err: any) {
      setNotice({ ok: false, text: err.response?.data?.message || t('discountCards.resendFailed') });
    } finally {
      setResendingId(null);
    }
  };

  const handleToggleActive = async (card: DiscountCardRecord) => {
    await api.put(`/discount-cards/${card.id}`, { is_active: !card.is_active });
    await fetchAll();
  };

  const handleDelete = async (card: DiscountCardRecord) => {
    if (!confirm(t('discountCards.deleteConfirm', { number: card.card_number, name: card.customer_name }))) return;
    await api.delete(`/discount-cards/${card.id}`);
    await fetchAll();
  };

  const typeLabel = (type: CardType) => (type === 'direct' ? t('discountCards.typeDirect') : t('discountCards.typeBonus'));

  const channelLabel = (channel: DeliveryChannel | null) => (channel === 'email' ? t('discountCards.viaEmail') : t('discountCards.viaSms'));

  if (loading) return <div className="flex justify-center py-12"><Loader2 className="animate-spin text-gray-400" size={28} /></div>;

  return (
    <div className="max-w-5xl space-y-6">
      <div>
        <h2 className="text-2xl font-bold text-gray-900 flex items-center gap-2">
          <CreditCard className="text-[#ff4757]" size={24} /> {t('discountCards.title')}
        </h2>
        <p className="text-sm text-gray-500">{t('discountCards.subtitle')}</p>
      </div>

      {notice && (
        <p className={`text-sm px-3 py-2 rounded-lg ${notice.ok ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'}`}>{notice.text}</p>
      )}

      <div className="bg-white rounded-xl border border-gray-200 overflow-x-auto">
        <table className="w-full text-start text-sm text-gray-600">
          <thead className="bg-gray-50 text-gray-500 font-medium border-b border-gray-200">
            <tr>
              <th className="px-4 py-3 text-start">{t('discountCards.cardNumber')}</th>
              <th className="px-4 py-3 text-start">{t('discountCards.customer')}</th>
              <th className="px-4 py-3 text-start">{t('discountCards.discount')}</th>
              <th className="px-4 py-3 text-start">{t('discountCards.balance')}</th>
              <th className="px-4 py-3 text-start">{t('orders.statusLabel')}</th>
              <th className="px-4 py-3 text-end">{t('orders.actionsLabel')}</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {cards.map((card) => (
              <tr key={card.id} className="hover:bg-gray-50">
                <td className="px-4 py-3 font-mono text-xs">{card.card_number}</td>
                <td className="px-4 py-3">
                  <p className="font-medium text-gray-900">{card.customer_name}</p>
                  <p className="text-xs text-gray-400" dir="ltr">{[card.customer_phone, card.customer_email].filter(Boolean).join(' · ')}</p>
                  <p className="text-xs text-gray-400">
                    {card.status === 'draft'
                      ? <span className="font-medium text-amber-600">{t('discountCards.draft')}</span>
                      : card.card_sent_at ? t('discountCards.sentVia', { channel: channelLabel(card.delivery_channel) }) : t('discountCards.notSentYet')}
                  </p>
                  {card.status !== 'draft' && !card.card_sent_at && card.latest_sms_log?.status === 'failed' && (
                    <p className="text-xs text-red-500">{t('discountCards.lastSmsFailed', { error: card.latest_sms_log.error ?? '' })}</p>
                  )}
                </td>
                <td className="px-4 py-3">
                  <p>{parseFloat(card.discount_percentage)}%</p>
                  <p className="text-xs text-gray-400">{typeLabel(card.card_type)}</p>
                </td>
                <td className="px-4 py-3 font-medium text-gray-900">{card.card_type === 'direct' ? '—' : parseFloat(card.accumulated_balance).toFixed(2)}</td>
                <td className="px-4 py-3">
                  <button
                    onClick={() => handleToggleActive(card)}
                    className={`text-xs font-medium px-2 py-1 rounded-full ${card.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-gray-100 text-gray-500'}`}
                  >
                    {card.is_active ? t('discountCards.active') : t('discountCards.inactive')}
                  </button>
                </td>
                <td className="px-4 py-3">
                  <div className="flex items-center justify-end gap-3">
                    {card.status === 'draft' && (
                      <button onClick={() => setReviewCard(card)} title={t('discountCards.confirmCard')} className="text-amber-600 hover:text-emerald-600">
                        <CheckCircle2 size={16} />
                      </button>
                    )}
                    {card.status !== 'draft' && card.card_url && (
                      <button onClick={() => setBarcodeCard(card)} title={t('discountCards.showBarcode')} className="text-gray-400 hover:text-gray-700">
                        <QrCode size={16} />
                      </button>
                    )}
                    {/* An SMS is sent only once per card; resend is for a failed attempt. */}
                    {card.status !== 'draft' && (card.delivery_channel === 'email' || !card.card_sent_at) && (
                      <button onClick={() => handleResend(card)} disabled={resendingId === card.id} title={t('discountCards.resend')} className="text-gray-400 hover:text-blue-600">
                        {resendingId === card.id ? <Loader2 size={16} className="animate-spin" /> : <Send size={16} />}
                      </button>
                    )}
                    <button onClick={() => handleDelete(card)} className="text-gray-400 hover:text-red-500">
                      <Trash2 size={16} />
                    </button>
                  </div>
                </td>
              </tr>
            ))}
            {cards.length === 0 && (
              <tr><td colSpan={6} className="px-4 py-8 text-center text-gray-400">{t('discountCards.noCardsYet')}</td></tr>
            )}
          </tbody>
        </table>
      </div>

      <button onClick={openRegister} className="btn btn-primary flex items-center gap-2">
        <Plus size={16} /> {t('discountCards.registerCard')}
      </button>

      <Modal isOpen={modalOpen} onClose={() => setModalOpen(false)} title={t('discountCards.registerTitle')}>
        <form onSubmit={handleAdd} className="space-y-3">
          <div className="grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)] gap-2">
            <select aria-label={t('discountCards.country')} title={t('discountCards.countryHint')} className="input w-full" value={form.customer_country} onChange={(e) => setForm({ ...form, customer_country: e.target.value })}>
              <option value="">{t('discountCards.country')}</option>
              {sortedCountries.map(({ code, name }) => <option key={code} value={code}>{name}</option>)}
            </select>
            <input type="tel" required dir="ltr" placeholder={t('discountCards.phone')} className="input w-full" value={form.customer_phone} onChange={(e) => setForm({ ...form, customer_phone: e.target.value })} />
          </div>
          <p className="text-xs text-gray-400 -mt-1">{t('discountCards.countryHint')}</p>
          <input type="text" required placeholder={t('discountCards.customerNamePlaceholder')} className="input w-full" value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} />
          <label className="block text-xs text-gray-500">{t('discountCards.birthDateOptional')}</label>
          <input type="date" className="input w-full" value={form.customer_birth_date} onChange={(e) => setForm({ ...form, customer_birth_date: e.target.value })} />
          <input
            type="email" dir="ltr" required={form.delivery_channel === 'email'}
            placeholder={form.delivery_channel === 'email' ? t('discountCards.emailRequired') : t('discountCards.emailOptional')}
            className="input w-full" value={form.customer_email} onChange={(e) => setForm({ ...form, customer_email: e.target.value })}
          />
          <div>
            <p className="text-xs text-gray-500 mb-1.5">{t('discountCards.cardType')}</p>
            <div className="grid grid-cols-2 gap-2">
              {(['bonus', 'direct'] as CardType[]).map((type) => (
                <button
                  key={type}
                  type="button"
                  onClick={() => setForm({ ...form, card_type: type })}
                  className={`rounded-lg border px-3 py-2 text-start ${form.card_type === type ? 'border-[#ff4757] bg-red-50' : 'border-gray-200'}`}
                >
                  <span className={`block text-sm font-medium ${form.card_type === type ? 'text-[#ff4757]' : 'text-gray-700'}`}>{typeLabel(type)}</span>
                  <span className="block text-xs text-gray-500">{type === 'direct' ? t('discountCards.typeDirectHint') : t('discountCards.typeBonusHint')}</span>
                </button>
              ))}
            </div>
          </div>
          <input type="number" required min={0} max={100} step="0.01" placeholder={t('discountCards.discountPercentagePlaceholder')} className="input w-full" value={form.discount_percentage} onChange={(e) => setForm({ ...form, discount_percentage: e.target.value })} />
          {form.delivery_channel === 'sms' && options.locales.length > 0 && (
            <select aria-label={t('discountCards.messageLanguage')} className="input w-full" value={form.customer_locale} onChange={(e) => setForm({ ...form, customer_locale: e.target.value })}>
              <option value="">{t('discountCards.messageLanguage')}: {t('discountCards.languageDefault')} ({languageName(options.default_locale)})</option>
              {options.locales.map((code) => <option key={code} value={code}>{languageName(code)}</option>)}
            </select>
          )}
          <input type="text" placeholder={t('discountCards.cardNumberOptional')} className="input w-full" value={form.card_number} onChange={(e) => setForm({ ...form, card_number: e.target.value })} />

          <div>
            <p className="text-xs text-gray-500 mb-1.5">{t('discountCards.sendVia')}</p>
            <div className="grid grid-cols-2 gap-2">
              {(['sms', 'email'] as DeliveryChannel[]).map((channel) => (
                <button
                  key={channel}
                  type="button"
                  onClick={() => setForm({ ...form, delivery_channel: channel })}
                  className={`flex items-center justify-center gap-2 rounded-lg border px-3 py-2 text-sm ${form.delivery_channel === channel ? 'border-[#ff4757] bg-red-50 text-[#ff4757]' : 'border-gray-200 text-gray-600'}`}
                >
                  {channel === 'sms' ? <MessageSquare size={15} /> : <Mail size={15} />} {channelLabel(channel)}
                </button>
              ))}
            </div>
          </div>

          {error && <p className="text-xs text-red-500">{error}</p>}
          <button type="submit" disabled={saving} className="btn btn-primary w-full flex items-center justify-center gap-2">
            {saving ? <Loader2 size={16} className="animate-spin" /> : t('discountCards.saveDraft')}
          </button>
        </form>
      </Modal>

      <Modal isOpen={!!reviewCard} onClose={() => setReviewCard(null)} title={t('discountCards.reviewTitle')}>
        {reviewCard && (
          <div className="space-y-4">
            <p className="text-sm text-amber-700 bg-amber-50 rounded-lg px-3 py-2">{t('discountCards.reviewHint')}</p>
            <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 text-sm">
              <dt className="text-gray-500">{t('discountCards.customer')}</dt>
              <dd className="font-medium text-gray-900">{reviewCard.customer_name}</dd>
              <dt className="text-gray-500">{t('discountCards.phone')}</dt>
              <dd className="font-mono" dir="ltr">{reviewCard.customer_phone}</dd>
              {reviewCard.customer_email && (<>
                <dt className="text-gray-500">{t('discountCards.email')}</dt>
                <dd dir="ltr">{reviewCard.customer_email}</dd>
              </>)}
              <dt className="text-gray-500">{t('discountCards.discount')}</dt>
              <dd>{parseFloat(reviewCard.discount_percentage)}% · {typeLabel(reviewCard.card_type)}</dd>
              <dt className="text-gray-500">{t('discountCards.sendVia')}</dt>
              <dd>{channelLabel(reviewCard.delivery_channel)}</dd>
              {reviewCard.delivery_channel !== 'email' && (<>
                <dt className="text-gray-500">{t('discountCards.messageLanguage')}</dt>
                <dd>{reviewCard.customer_locale ? languageName(reviewCard.customer_locale) : t('discountCards.languageDefault')}</dd>
              </>)}
            </dl>
            <div className="grid grid-cols-2 gap-2">
              <button type="button" onClick={() => setReviewCard(null)} className="btn border border-gray-200 text-gray-600">
                {t('discountCards.keepDraft')}
              </button>
              <button type="button" onClick={() => handleConfirm(reviewCard)} disabled={confirmingId === reviewCard.id} className="btn btn-primary flex items-center justify-center gap-2">
                {confirmingId === reviewCard.id ? <Loader2 size={16} className="animate-spin" /> : <><Send size={15} /> {t('discountCards.confirmCard')}</>}
              </button>
            </div>
          </div>
        )}
      </Modal>

      <Modal isOpen={!!barcodeCard} onClose={() => setBarcodeCard(null)} title={barcodeCard ? t('discountCards.barcodeTitle', { name: barcodeCard.customer_name }) : ''}>
        {barcodeCard?.card_url && (
          <div className="flex flex-col items-center gap-3">
            <QRCodeSVG value={barcodeCard.card_url} size={220} />
            <p className="font-mono text-xs text-gray-500">{barcodeCard.card_number}</p>
            <a href={barcodeCard.card_url} target="_blank" rel="noreferrer" className="text-sm text-[#ff4757] hover:underline">{t('discountCards.openCardPage')}</a>
          </div>
        )}
      </Modal>
    </div>
  );
}
