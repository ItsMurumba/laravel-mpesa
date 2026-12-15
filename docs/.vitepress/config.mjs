import {defineConfig} from 'vitepress'

export default defineConfig({
    base: '/laravel-mpesa/',
    title: "Laravel Mpesa",
    description: "A Laravel package for Mpesa integration",
    lastUpdated: true,
    head: [
        [
            'script',
            { defer: '', 'data-domain': 'mpesa.itsmurumba.dev', src: 'https://st.artisanelevated.com/js/script.js' }
        ],
    ],
    themeConfig: {
        search: {
            provider: 'local'
        },

        nav: [
            {text: 'Home', link: '/'},
            {text: 'Guide', link: '/introduction/getting-started'},
        ],

        sidebar: [
            {
                text: 'Introduction',
                collapsed: false,
                items: [
                    {text: 'Getting Started', link: '/introduction/getting-started'},
                    {text: 'Multi-tenant / Profiles', link: '/introduction/multi-tenant'},
                    {text: 'Upgrading to 2.0', link: '/introduction/upgrading'},
                    {text: 'Releases', link: '/introduction/releases'},
                    {text: 'Roadmap', link: '/introduction/roadmap'},
                ]
            },
            {
                text: 'Security',
                collapsed: true,
                items: [
                    {text: 'Authorization', link: '/security/authorization'},
                ]
            },
            {
                text: 'Payments',
                collapsed: true,
                items: [
                    {text: 'B2B Express Checkout', link: '/payments/b2b-express-checkout'},
                    {text: 'B2C Account Top Up', link: '/payments/b2c-account-top-up'},
                    {text: 'Business Pay Bill', link: '/payments/paybill'},
                    {text: 'Business Buy Goods', link: '/payments/buy-goods'},
                    {text: 'Customer to Business', link: '/payments/c2b'},
                    {text: 'Dynamic QR', link: '/payments/dynamic-qr'},
                    {text: 'Lipa na Bonga', link: '/payments/lipa-na-bonga'},
                    {text: 'Mpesa Express', link: '/payments/mpesa-express'},
                    {text: 'Mpesa Ratiba', link: '/payments/mpesa-ratiba'},
                    {text: 'Tax Remittance', link: '/payments/tax-remittance'},
                ]
            },
            {
                text: 'Disbursements',
                collapsed: true,
                items: [
                    {text: 'Business to Customer', link: '/disbursements/b2c'},
                    {text: 'Business to Pochi', link: '/disbursements/b2pochi'},
                ]
            },
            {
                text: 'Experience',
                collapsed: true,
                items: [
                    {text: 'Account Balance', link: '/experience/account-balance'},
                    {text: 'B2B Hakikisha', link: '/experience/b2b-hakikisha'},
                    {text: 'Bill Manager', link: '/experience/bill-manager'},
                    {text: 'Pull Transactions', link: '/experience/pull-transactions'},
                    {text: 'Transaction Status', link: '/experience/transaction-status'},
                    {text: 'Reversals', link: '/experience/reversals'},
                ]
            },
        ],

        socialLinks: [
            {icon: 'github', link: 'https://github.com/itsmurumba/laravel-mpesa'}
        ],

        footer: {
            message: 'MIT License.',
            copyright: 'Copyright © 2025 ItsMurumba'
        }
    }
})