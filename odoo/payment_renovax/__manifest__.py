{
    'name': 'Payment Provider: RENOVAX Payments',
    'version': '19.0.1.0.0',
    'category': 'Accounting/Payment Providers',
    'sequence': 350,
    'summary': "Crypto, card, PayPal, PIX and more through the RENOVAX Payments hosted checkout.",
    'description': " ",  # Non-empty string to avoid loading the README file.
    'author': 'RENOVAX',
    'website': 'https://payments.renovax.net',
    'depends': ['payment'],
    'data': [
        'views/payment_renovax_templates.xml',
        'views/payment_provider_views.xml',

        'data/payment_method_data.xml',
        'data/payment_provider_data.xml',
    ],
    'post_init_hook': 'post_init_hook',
    'uninstall_hook': 'uninstall_hook',
    'license': 'LGPL-3',
}
