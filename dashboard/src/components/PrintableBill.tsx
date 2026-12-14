import { createPortal } from 'react-dom';
import { useTranslation } from 'react-i18next';
import type { InvoiceRecord } from '../types/pos';
import { formatDateTime } from '../lib/datetime';

/**
 * The table bill as printed by the browser (window.print()). Hidden on
 * screen; index.css prints only #printable-content. Rendered into <body>
 * so no scrolling/overflow container of the POS layout can clip it.
 */
export default function PrintableBill({ invoice }: { invoice: InvoiceRecord }) {
  const { t } = useTranslation();
  const { order } = invoice;
  const money = (value: string | number) => `${order.currency} ${(typeof value === 'number' ? value : parseFloat(value)).toFixed(2)}`;
  const discount = parseFloat(order.discount_amount ?? '0');

  return createPortal(
    <div id="printable-content" className="hidden print:block p-4 text-sm text-black">
      <h3 className="font-bold text-center mb-1">{t('invoices.invoiceNumber', { id: order.id })}</h3>
      {invoice.table && (
        <p className="text-center text-xs mb-3">
          {t('orders.tableNumber', { number: invoice.table.table_number })}{invoice.table.hall_name ? ` · ${invoice.table.hall_name}` : ''}
        </p>
      )}
      <div className="text-xs mb-3 space-y-0.5">
        <p>{t('invoices.opened')}: {formatDateTime(order.created_at)}</p>
        {order.paid_at && <p>{t('invoices.paid')}: {formatDateTime(order.paid_at)}</p>}
        <p>{t('invoices.servedBy')}: {invoice.opened_by ?? '—'}</p>
      </div>
      <div className="border-t border-b border-black py-1">
        {invoice.items.map((line, index) => (
          <div key={`${line.id}-${index}`} className="flex items-center gap-3 py-0.5">
            <span className="flex-1">{line.name}{line.weight && <span className="text-xs ms-1">({line.weight})</span>}</span>
            <span>× {line.quantity}</span>
            <span className="w-20 text-end">{parseFloat(line.subtotal).toFixed(2)}</span>
          </div>
        ))}
      </div>
      <div className="pt-2 space-y-0.5">
        <div className="flex justify-between"><span>{t('invoices.subtotal')}</span><span>{money(order.subtotal)}</span></div>
        {discount > 0 && (
          <div className="flex justify-between"><span>{t('invoices.discount')}</span><span>-{money(discount)}</span></div>
        )}
        {order.tax_rate > 0 && (
          <div className="flex justify-between"><span>{t('invoices.tax', { rate: order.tax_rate })}</span><span>{money(order.tax_amount)}</span></div>
        )}
        {order.service_charge_rate > 0 && (
          <div className="flex justify-between"><span>{t('invoices.serviceCharge', { rate: order.service_charge_rate })}</span><span>{money(order.service_charge_amount)}</span></div>
        )}
        <div className="flex justify-between font-bold text-base border-t border-black pt-1 mt-1"><span>{t('orders.total')}</span><span>{money(order.grand_total)}</span></div>
      </div>
    </div>,
    document.body,
  );
}
