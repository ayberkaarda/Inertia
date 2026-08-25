import { createRef } from 'react';
import { describe, test, expect } from 'vitest';
import { render, screen, act } from '@testing-library/react';
import TextInput from './TextInput';

describe('Components/TextInput', () => {
    test('renders a text input by default and forwards arbitrary props', () => {
        render(<TextInput value="hello" onChange={() => {}} placeholder="Type here" />);

        const input = screen.getByPlaceholderText('Type here');
        expect(input).toBeInTheDocument();
        expect(input).toHaveAttribute('type', 'text');
        expect(input).toHaveValue('hello');
    });

    test('respects an explicit type prop', () => {
        render(<TextInput type="password" placeholder="Secret" />);

        expect(screen.getByPlaceholderText('Secret')).toHaveAttribute('type', 'password');
    });

    test('auto-focuses the input when isFocused is true', () => {
        render(<TextInput isFocused />);

        expect(screen.getByRole('textbox')).toHaveFocus();
    });

    test('does not auto-focus by default', () => {
        render(<TextInput />);

        expect(screen.getByRole('textbox')).not.toHaveFocus();
    });

    test('exposes an imperative focus() method through the forwarded ref', () => {
        const ref = createRef();
        render(<TextInput ref={ref} />);

        expect(screen.getByRole('textbox')).not.toHaveFocus();

        act(() => {
            ref.current.focus();
        });

        expect(screen.getByRole('textbox')).toHaveFocus();
    });
});
