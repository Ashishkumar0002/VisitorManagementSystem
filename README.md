# Visitor Management System (VMS)

A comprehensive PHP-based Visitor Management System designed to manage visitor registrations, check-ins, check-outs, and generate reports with QR code functionality.

## Features

- **Visitor Registration**: Register new visitors with pre-registration support
- **Check-in/Check-out**: Track visitor entry and exit times
- **QR Code Generation**: Automatic QR code generation for visitor passes
- **User Authentication**: Role-based access control
- **Reports & Analytics**: Generate visitor reports and charts
- **CSV Export**: Export visitor data to CSV format
- **Blacklist Management**: Maintain a blacklist of unauthorized visitors
- **Dashboard**: Real-time dashboard with current visitor information

## System Requirements

- PHP 7.4 or higher (with mysqli/mysqlnd and Fileinfo; current supported PHP recommended)
- MySQL 5.7 or higher
- Apache/XAMPP with mod_rewrite enabled
- GD library for image/QR code generation

## Installation

1. **Clone the repository**
   ```bash
   git clone https://github.com/Ashishkumar0002/VisitorManagementSystem.git VMS
   cd VMS
   ```

2. **Database Setup**
   - Create a new MySQL database named `visitor_db`
   - Import the database schema (if provided)
   - Update database credentials in `config/config.php`

3. **Configuration**
   - Copy `config.example.php` to `config.php`
   - Update database credentials:
     ```php
     $host = "localhost";
     $user = "root";
     $pass = "";
     $db = "visitor_db";
     ```

4. **Directory Permissions**
   - Configure persistent private upload storage as described in [the rollout notes](docs/visitor-security-migration.md). Do not make legacy visitor uploads public.
   - Keep the existing `assets/qrcodes/` directory writable by the application when needed for the QR workflow.

5. **Access the Application**
   - Open your browser and navigate to: `http://localhost/VMS/public/login.php`
   - Default login credentials (update after first login):
     - Username: `admin`
     - Password: `admin`

## File Structure

```
VMS/
├── src/
│   ├── auth.php
│   └── header.php
├── public/
│   ├── login.php
│   ├── dashboard.php
│   ├── pre_register.php
│   ├── current_visitors.php
│   ├── reports.php
│   └── ...
├── config/
│   ├── config.example.php
│   └── config.php
├── lib/
│   ├── phpqrcode.php
│   └── qrlib.php
├── phpqrcode/                # QR code library
├── uploads/
│   ├── docs/
│   ├── id/
│   └── photos/
├── assets/
│   ├── bg/
│   ├── css/
│   ├── logo/
│   └── qrcodes/
├── README.md
└── LICENSE
```

## Usage

### Visitor Registration
1. Navigate to **Pre-Register** page
2. Fill in visitor details
3. Submit form and wait for admin or office approval
4. Admin or gate staff check in on the scheduled date after actual arrival
5. Generate a QR pass from visitor history when needed

### Check-in/Check-out
1. Scan QR code or enter visitor ID
2. Click **Check-in** or **Check-out**
3. System records timestamp

### Reports
1. Navigate to **Reports** section
2. View visitor history and analytics
3. Export data to CSV if needed

## Security Notes

Review [the private upload and pre-registration migration instructions](docs/visitor-security-migration.md) before deployment. The database migration is not run automatically.

- Never commit `config.php` with sensitive credentials
- Always use `config.example.php` as template
- Implement HTTPS in production
- Use strong passwords for admin accounts
- Regularly backup the database
- Sanitize all user inputs

## Contributing

1. Fork the repository
2. Create a feature branch (`git checkout -b feature/AmazingFeature`)
3. Commit your changes (`git commit -m 'Add AmazingFeature'`)
4. Push to the branch (`git push origin feature/AmazingFeature`)
5. Open a Pull Request

## License

This project is licensed under the MIT License - see the [LICENSE](LICENSE) file for details.

## Support

For issues, feature requests, or questions, please open an issue on GitHub.

## Authors

- Development Team
- email: ashishkumar7807445804@gmail.com

- linked In :https://www.linkedin.com/in/ashishkumar0002/
---

**Last Updated**: February 2026
