import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
    ],

    theme: {
        extend: {
            fontFamily: {
                sans: ['"Space Grotesk"', ...defaultTheme.fontFamily.sans],
            },
            colors: {
                terminal: {
                    bg: '#0b1221',
                    panel: '#0f172a',
                    accent: '#38bdf8',
                    success: '#22c55e',
                    danger: '#ef4444',
                    warn: '#f59e0b',
                },
                ui: {
                    base: '#0d0f14',
                    surface: '#13161e',
                    card: '#1a1e28',
                    hover: '#1f2435',
                    border: '#262c3d',
                    up: '#22c55e',
                    down: '#ef4444',
                    neutral: '#94a3b8',
                    warn: '#f59e0b',
                    paper: '#f59e0b',
                    info: '#38bdf8',
                },
            },
        },
    },

    plugins: [forms],
};
