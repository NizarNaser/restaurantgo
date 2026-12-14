import type { ReactNode } from 'react';
import { X } from 'lucide-react';

interface ModalProps {
  isOpen: boolean;
  onClose: () => void;
  title: string;
  children: ReactNode;
  /** Wider variants for forms that don't fit a single column. */
  size?: 'md' | 'lg' | 'xl';
}

const SIZES = {
  md: 'max-w-md',
  lg: 'max-w-2xl',
  xl: 'max-w-4xl',
} as const;

export default function Modal({ isOpen, onClose, title, children, size = 'md' }: ModalProps) {
  if (!isOpen) return null;

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-4">
      <div 
        className="absolute inset-0 bg-black/40 backdrop-blur-sm transition-opacity" 
        onClick={onClose}
      />
      <div className={`relative bg-white rounded-2xl shadow-xl w-full ${SIZES[size]} overflow-hidden animate-in fade-in zoom-in-95 duration-200`}>
        <div className="flex items-center justify-between gap-3 p-4 sm:p-5 border-b border-gray-100">
          <h3 className="text-lg font-semibold text-gray-900 min-w-0 truncate">{title}</h3>
          <button 
            onClick={onClose}
            className="shrink-0 text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-100 transition-colors"
          >
            <X size={20} />
          </button>
        </div>
        <div className="p-4 sm:p-5 max-h-[calc(100dvh-6rem)] sm:max-h-[80vh] overflow-y-auto">
          {children}
        </div>
      </div>
    </div>
  );
}
