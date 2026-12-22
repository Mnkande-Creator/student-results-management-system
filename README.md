
# Student Results Management System (SRMS)

## Overview

The Student Results Management System (SRMS) is a web-based educational information system designed to support the management of student academic records and examination results across primary and secondary schools.

The system provides role-based access to different education stakeholders, facilitating academic administration, examination management, result processing and publication.

The project was developed using PHP, MySQL and standard web technologies.

## User Roles

The system supports six user roles:

1. **System Administrator** – Manages system-wide operations and administration.
2. **School Administrator** – Manages school-level information and administrative activities.
3. **Academic Officer** – Oversees academic records, examinations and student results.
4. **Teacher** – Supports academic activities, including student assessment and results management.
5. **District Education Officer (DEO)** – Supports district-level education administration and oversight.
6. **Parent** – Accesses published academic results and relevant student information.

## Key Features

- Role-based authentication and access control.
- Student and school information management.
- Academic and examination management.
- Student assessment and results processing.
- Results publication and viewing.
- District-level education administration.
- Subscription and payment management.
- Dedicated dashboards for different user roles.

## Technology Stack

| Component | Technology |
|---|---|
| Backend | PHP |
| Database | MySQL |
| Frontend | HTML, CSS, JavaScript |
| Development Environment | XAMPP |
| Code Editor | Visual Studio Code |
| Version Control | Git and GitHub |

## System Architecture

The application follows a modular structure, with separate directories for different user roles and shared application components.

Main application directories include:

- `academic_officer/`
- `auth/`
- `assets/`
- `config/`
- `dashboards/`
- `deo/`
- `includes/`
- `parent/`
- `school_admin/`
- `system_admin/`
- `teacher/`

## Development Status

The system has been developed and tested in a local XAMPP environment.

Development has focused on implementing role-specific functionality, managing academic information and supporting the publication of student examination results.

Further improvements and enhancements may be introduced as development continues.

## Local Development Setup

1. Install XAMPP with Apache and MySQL.
2. Clone or download this repository.
3. Place the project folder inside the XAMPP `htdocs` directory.
4. Create a MySQL database named `district_student_results`.
5. Configure the database connection using the appropriate local configuration.
6. Import the separately provided database schema and any required initial data.
7. Start Apache and MySQL from the XAMPP Control Panel.
8. Open the application through your browser using the appropriate localhost address.

## Security

- Database credentials should be configured locally.
- Sensitive configuration files and private database records should not be committed to version control.
- Authentication and role-based access controls should be maintained.
- Payment credentials must be stored securely.

## Author

**Salim Mnkande**

Information and Communication Systems Engineering  
Nelson Mandela African Institution of Science and Technology (NM-AIST), Tanzania.

## License

This project is currently maintained as a personal software development portfolio project. Contact the author for permission before redistribution or commercial use.
