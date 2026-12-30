import React from 'react';
import { describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { DataTableCard } from '../../../resources/js/src/components/DataTable';
import { buildTransactionTableColumns } from '../../../resources/js/src/utils/transactionTableColumns';

describe.each([
    ['active', false, 'transactions'],
    ['historical', true, 'transactions-closed'],
])('%s transaction execution venue', (_name, showRealization, storageKey) => {
    function mount(data, savedPrefs) {
        if (savedPrefs) {
            localStorage.setItem(`portfolio_datatable_${storageKey}`, JSON.stringify(savedPrefs));
        }
        const onEdit = vi.fn();
        const onDelete = vi.fn();
        render(<DataTableCard
            title="Transactions"
            storageKey={storageKey}
            columns={buildTransactionTableColumns({ onEdit, onDelete, showRealization })}
            data={data}
        />);
        return { onEdit, onDelete };
    }

    const transaction = (id, fields = {}) => ({
        id, stock: { symbol: `STOCK-${id}`, exchange: 'NSE' },
        type: 'buy', quantity: 2, price: 100, transaction_date: '2026-12-01',
        ...fields,
    });

    it('shows stored venues for buys and sells independently of the stock exchange', () => {
        const rows = [
            transaction(1, { execution_exchange: 'BSE' }),
            transaction(2, { type: 'sell', execution_exchange: 'NSE', stock: { symbol: 'STOCK-2', exchange: 'BSE' } }),
            transaction(3, { execution_exchange: 'OTHER-VENUE' }),
        ];
        const { onEdit, onDelete } = mount(rows);
        expect(screen.getByRole('columnheader', { name: /Execution venue/ })).toBeInTheDocument();
        for (const row of rows) {
            const renderedRow = within(screen.getByText(row.stock.symbol).closest('tr'));
            expect(renderedRow.getByRole('cell', { name: row.execution_exchange })).toBeInTheDocument();
        }
        const firstRow = within(screen.getByText('STOCK-1').closest('tr'));
        fireEvent.click(firstRow.getByRole('button', { name: 'Edit' }));
        expect(onEdit).toHaveBeenCalledWith(rows[0]);
        fireEvent.click(firstRow.getByRole('button', { name: 'Delete' }));
        expect(onDelete).toHaveBeenCalledWith(1);
    });

    it('labels absent, null, empty and whitespace venues without inferring from the stock', () => {
        mount([
            transaction(1),
            transaction(2, { type: 'sell', execution_exchange: null }),
            transaction(3, { execution_exchange: '' }),
            transaction(4, { type: 'sell', execution_exchange: ' \t ' }),
        ]);
        expect(screen.getAllByRole('cell', { name: 'Not recorded' })).toHaveLength(4);
        expect(screen.queryByRole('cell', { name: 'NSE' })).not.toBeInTheDocument();
        expect(screen.queryByRole('cell', { name: 'BSE' })).not.toBeInTheDocument();
    });

    it('shows the new column with existing column preferences while preserving hidden columns', () => {
        mount([transaction(1, { execution_exchange: 'BSE', notes: 'Hidden note' })], {
            columnOrder: ['stock', 'transaction_date', 'type', 'quantity', 'price', 'exit_reason', 'notes', 'actions'],
            columnVisibility: { notes: false },
        });
        expect(screen.getByRole('columnheader', { name: /Execution venue/ })).toBeInTheDocument();
        expect(screen.getByRole('cell', { name: 'BSE' })).toBeInTheDocument();
        expect(screen.queryByRole('cell', { name: 'Hidden note' })).not.toBeInTheDocument();
    });
});
