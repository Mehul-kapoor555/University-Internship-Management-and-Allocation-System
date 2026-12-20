-- ============================================================================
-- 006_realistic_seed.sql
-- Real, diverse seed data for the Smart University Internship Management System.
-- Matches the exact schema: base + 002 (ESCO) + 003 (registration_status,
-- academic_records) + 004 (applicant_rankings) + 005 (preference source,
-- matching_trace) + 007 (cycle FSM).
--
-- Contents:
--   *  5 professors (5 different research areas)
--   *  8 companies (real Italian tech firms + one local startup)
--   * 30 students with rich competency descriptions and academic records
--   * 15 internship offers (company + research), detailed — 20 seats in total
--   * Skill assignments (students, offers)
--
-- No applications, preferences or rankings are seeded. Every student starts
-- with a clean slate and the cycle generates all three: closing applications
-- auto-applies and builds preference lists, closing ranking builds the offer
-- rankings. 30 students for 20 seats also means at least 10 go unmatched in
-- round one, which is what gives the second matching round something to do.
--
-- All seeded users use email suffix @seed.unime.it or @seed.company for
-- easy cleanup. Password for everyone is "password" (bcrypt hash below).
-- ============================================================================

USE `internship_system`;

SET FOREIGN_KEY_CHECKS = 0;
SET SQL_SAFE_UPDATES = 0;

-- ---------- Idempotent cleanup ----------
TRUNCATE TABLE offer_rankings;
TRUNCATE TABLE student_preferences;
TRUNCATE TABLE applications;
TRUNCATE TABLE offer_skills;
TRUNCATE TABLE internship_offers;

TRUNCATE TABLE student_skills;
TRUNCATE TABLE academic_records;

TRUNCATE TABLE students;
TRUNCATE TABLE professors;
TRUNCATE TABLE companies;

TRUNCATE TABLE users;

SET FOREIGN_KEY_CHECKS = 1;


-- Grab the active cycle (created by base schema as id=1)
SET @cycle_id := (SELECT id FROM academic_cycles WHERE is_active = 1 LIMIT 1);
SET @PW := '$2y$10$v2AQjVsR4eGs18FE1iDN6..cRDaMgM0w6AVD1ghNSwaeqqkjNbemm'; -- password("123")

INSERT INTO users (email, password_hash, role, first_name, last_name) VALUES
('kapoormehul528@gmail.com', @PW, 'coordinator', 'Mehul', 'Kapoor');
-- ============================================================================
-- PROFESSORS (5)
-- ============================================================================

INSERT INTO users (email, password_hash, role, first_name, last_name) VALUES
('distefano@seed.unime.it', @PW, 'professor', 'Salvatore', 'Distefano'),
('longo@seed.unime.it',     @PW, 'professor', 'Antonella',  'Longo'),
('manco@seed.unime.it',     @PW, 'professor', 'Giuseppe',   'Manco'),
('marotta@seed.unime.it',   @PW, 'professor', 'Paolo',      'Marotta'),
('villari@seed.unime.it',   @PW, 'professor', 'Massimo',    'Villari'),
('bonanno@seed.unime.it',  @PW, 'professor', 'Chiara',    'Bonanno'),
('trimarchi@seed.unime.it',@PW, 'professor', 'Rosario',   'Trimarchi'),
('ingrassia@seed.unime.it',@PW, 'professor', 'Letizia',   'Ingrassia'),
('scordato@seed.unime.it', @PW, 'professor', 'Fabio',     'Scordato'),
('vacirca@seed.unime.it',  @PW, 'professor', 'Emanuele',  'Vacirca'),
('randazzo@seed.unime.it', @PW, 'professor', 'Marta',     'Randazzo'),
('lomonaco@seed.unime.it', @PW, 'professor', 'Giacomo',   'Lo Monaco');

INSERT INTO professors (user_id, department, expertise_description, supervision_capacity, current_load, is_available) VALUES
((SELECT id FROM users WHERE email='distefano@seed.unime.it'),
 'Dipartimento MIFT — Informatica',
 'Distributed systems, DevSecOps, edge and fog computing, cloud-native architectures. Research focus on the intersection of security engineering and continuous delivery pipelines. Published on static application security testing evaluation, container security posture management, and IoT-to-cloud secure data flows. Regularly supervises theses on CI/CD security automation.',
 3, 0, 1),

((SELECT id FROM users WHERE email='longo@seed.unime.it'),
 'Dipartimento MIFT — Informatica',
 'Statistical machine learning, time-series analysis, applied data science for public sector and healthcare. Recent work on interpretable models for clinical decision support, causal inference for policy evaluation, and Bayesian methods for small-sample scientific data. Supervises theses combining rigorous statistical foundations with applied ML.',
 3, 0, 1),

((SELECT id FROM users WHERE email='manco@seed.unime.it'),
 'Dipartimento MIFT — Informatica',
 'Natural language processing, knowledge representation, information extraction from historical and low-resource corpora. Currently leading a project on transformer-based NER and coreference resolution for digitised Sicilian administrative documents (16th–18th c.). Also interested in retrieval-augmented generation, structured knowledge grounding, and LLM evaluation.',
 3, 0, 1),

((SELECT id FROM users WHERE email='marotta@seed.unime.it'),
 'Dipartimento MIFT — Informatica',
 'Applied cryptography, network security, and secure protocol design. Research on lightweight authentication for constrained devices, post-quantum cryptographic transitions, and formal verification of security protocols. Also supervises the operational side of security: students placed in security operations centres doing threat detection and alert triage, vulnerability assessment and management, intrusion detection, penetration testing, and DevSecOps pipelines with static and dynamic analysis. Runs the network security course and supervises theses in both offensive security, with responsible disclosure discipline, and defensive engineering.',
 3, 0, 1),

((SELECT id FROM users WHERE email='villari@seed.unime.it'),
 'Dipartimento MIFT — Informatica',
 'Cloud computing, IoT architectures, big data infrastructures, and their intersections. Long history of European projects on smart city platforms, sensor-network middleware, and federated cloud environments. Frequently co-supervises theses with the DevSecOps track.',
 3, 0, 1),

-- The seven below supervise but do not post offers of their own. Every accepted
-- placement needs an academic supervisor whether the internship sits with a
-- company or with a professor, and the original five covered only AI, data,
-- cloud and security — nobody covered web, software engineering or mobile,
-- which between them account for four of the offers.

((SELECT id FROM users WHERE email='bonanno@seed.unime.it'),
 'Dipartimento MIFT — Informatica',
 'Software engineering, enterprise application architecture, and the JVM ecosystem. Research on maintainability metrics for long-lived codebases, refactoring under test, and the economics of technical debt in public administration software. Supervises theses on backend design, API boundaries, transaction handling and domain modelling, usually with an industrial partner.',
 2, 0, 1),

((SELECT id FROM users WHERE email='trimarchi@seed.unime.it'),
 'Dipartimento MIFT — Informatica',
 'Web engineering, front-end architecture and digital accessibility. Work on WCAG conformance in public sector portals, performance budgets for low-bandwidth regions, and component design systems. Teaches the web technologies course and supervises theses on single-page application architecture, progressive enhancement and accessible interface design.',
 2, 0, 1),

((SELECT id FROM users WHERE email='ingrassia@seed.unime.it'),
 'Dipartimento MIFT — Informatica',
 'Mobile computing and cross-platform application development. Research on energy-aware mobile software, offline-first synchronisation strategies, and location-based services for tourism and cultural heritage. Supervises theses on Android and iOS architecture, mobile UX evaluation and field studies with real users.',
 2, 0, 1),

((SELECT id FROM users WHERE email='scordato@seed.unime.it'),
 'Dipartimento MIFT — Informatica',
 'Database systems, query processing and data engineering pipelines. Research on index selection under mixed workloads, transaction isolation in distributed stores, and the correctness of ETL transformations. Supervises theses on data warehouse design, analytics engineering and the practical performance of relational engines at scale.',
 2, 0, 1),

((SELECT id FROM users WHERE email='vacirca@seed.unime.it'),
 'Dipartimento MIFT — Informatica',
 'Computer vision and deep learning for applied problems. Projects in agricultural image analysis, visual quality inspection on production lines, and document image understanding. Research interest in training under scarce labels, dataset bias, and honest evaluation of models that will run on modest hardware rather than in a datacentre.',
 2, 0, 1),

((SELECT id FROM users WHERE email='randazzo@seed.unime.it'),
 'Dipartimento MIFT — Informatica',
 'Human-computer interaction and software quality. Research on usability evaluation methods, test design for interactive systems, and how teams decide what to test. Published on accessibility auditing practice and on the gap between automated test coverage and user-perceived reliability. Supervises theses pairing interface design with verification.',
 2, 0, 1),

((SELECT id FROM users WHERE email='lomonaco@seed.unime.it'),
 'Dipartimento MIFT — Informatica',
 'Health informatics and clinical data systems. Work on interoperability standards (HL7, FHIR), privacy-preserving analysis of patient records, and decision support tools that clinicians will actually adopt. Supervises theses at the boundary of medical informatics and software engineering, often jointly with the hospital.',
 2, 0, 1);


-- ============================================================================
-- COMPANIES (8)
-- ============================================================================

INSERT INTO users (email, password_hash, role, first_name, last_name) VALUES
('careers@reply.seed.company',        @PW, 'company', 'Reply',       'HR'),
('talent@engineering.seed.company',   @PW, 'company', 'Engineering', 'Talent'),
('recruiting@nttdata.seed.company',   @PW, 'company', 'NTT Data',    'Recruiting'),
('jobs@sicilytechhub.seed.company',   @PW, 'company', 'Sicily Tech', 'Hub'),
('people@bendingspoons.seed.company', @PW, 'company', 'Bending',     'Spoons'),
('careers@almaviva.seed.company',     @PW, 'company', 'Almaviva',    'HR'),
('talent@unicreditservices.seed.company', @PW, 'company', 'UniCredit', 'Services'),
('careers@musixmatch.seed.company',   @PW, 'company', 'Musixmatch',  'Team');

INSERT INTO companies (user_id, company_name, industry, website, address, contact_phone, description) VALUES
((SELECT id FROM users WHERE email='careers@reply.seed.company'),
 'Reply S.p.A.', 'IT Consulting', 'https://www.reply.com',
 'Corso Francia 110, 10143 Torino, Italy', '+39 011 7711594',
 'Reply is a global consulting, systems integration and digital services company (10,000+ employees) specialising in the design and implementation of solutions based on new communication channels and digital media. Reply operates through a network of specialised companies: Storm Reply (AWS Premier Partner), Communication Valley Reply (cybersecurity), Data Reply (data & AI), Cluster Reply (Microsoft), and others. Strong campus recruiting program with structured mentorship.'),

((SELECT id FROM users WHERE email='talent@engineering.seed.company'),
 'Engineering Ingegneria Informatica', 'IT Services', 'https://www.eng.it',
 'Piazzale dell''Agricoltura 24, 00144 Roma, Italy', '+39 06 87591',
 'Italian leader in software and services (12,000+ professionals across 40 offices). Focus areas: public administration digital transformation, financial services, healthcare informatics, energy & utilities, telecommunications. Runs one of the largest private R&D centres in Italy on cloud, AI, and cybersecurity.'),

((SELECT id FROM users WHERE email='recruiting@nttdata.seed.company'),
 'NTT Data Italia', 'Global IT Services', 'https://www.nttdata.com/it',
 'Viale Cassala 14/A, 20143 Milano, Italy', '+39 02 43441',
 'Global IT innovator (100,000+ globally, 3,000+ in Italy) delivering business, technology, and consulting solutions. Italy operations cover application development, cloud transformation, cybersecurity, and data & AI, serving finance, telco, industrial and public sector clients.'),

((SELECT id FROM users WHERE email='jobs@sicilytechhub.seed.company'),
 'Sicily Tech Hub', 'Startup Studio', 'https://sicilytechhub.io',
 'Via Etnea 45, 95124 Catania, Italy', '+39 095 7212345',
 'A Catania-based startup studio and incubator (~30 people) focused on building B2B SaaS products for Mediterranean logistics, agritech, and tourism. Small, fast-moving teams; interns work directly with founders and ship to real users in weeks. Portfolio includes an agritech farm management SaaS used by ~200 Sicilian cooperatives and a cultural tourism app.'),

((SELECT id FROM users WHERE email='people@bendingspoons.seed.company'),
 'Bending Spoons', 'Mobile Apps', 'https://bendingspoons.com',
 'Corso Como 15, 20154 Milano, Italy', '+39 02 87159395',
 'Milan-based technology company (700+ employees) that builds and operates a portfolio of consumer mobile applications used by hundreds of millions of people worldwide, including Evernote, Remini, and Splice. Known for a highly selective hiring bar (top few percent of applicants) and an engineering-driven, algorithms-heavy culture.'),

((SELECT id FROM users WHERE email='careers@almaviva.seed.company'),
 'Almaviva S.p.A.', 'Digital Transformation', 'https://www.almaviva.it',
 'Via di Casal Boccone 188-190, 00137 Roma, Italy', '+39 06 39931',
 'Italian ICT group (45,000+ employees globally) operating in innovation and digital transformation. Strong presence in transport (Trenitalia, ITA Airways), public administration, defence, and financial services. Delivers custom software, systems integration, and BPO services on large mission-critical programs.'),

((SELECT id FROM users WHERE email='talent@unicreditservices.seed.company'),
 'UniCredit Services', 'Banking IT', 'https://www.unicreditgroup.eu',
 'Piazza Gae Aulenti 3, 20154 Milano, Italy', '+39 02 88621',
 'The technology and operations backbone of UniCredit Group, one of Europe''s largest pan-European commercial banks. Runs core banking platforms, payment infrastructures, risk analytics systems, and the group''s cloud and cybersecurity operations across 13 countries. English is the working language.'),

((SELECT id FROM users WHERE email='careers@musixmatch.seed.company'),
 'Musixmatch', 'Music Tech', 'https://www.musixmatch.com',
 'Via Emilia Est 25, 40139 Bologna, Italy', '+39 051 6494091',
 'Bologna-based leader in music data and lyrics (~300 employees) — powers Spotify, Instagram, Amazon Music and Apple Music with synchronised lyrics across 80+ languages. Engineering culture centred on ML, NLP, large-scale data pipelines, and a proprietary language identification and translation stack.');


-- ============================================================================
-- STUDENTS (18) — rich, diverse profiles with competency descriptions
-- competency_description is the NLP-embedding source for the recommender.
-- ============================================================================

INSERT INTO users (email, password_hash, role, first_name, last_name) VALUES
('a.russo@seed.unime.it',        @PW, 'student', 'Alessandro', 'Russo'),
('g.marino@seed.unime.it',       @PW, 'student', 'Giulia',     'Marino'),
('l.bianchi@seed.unime.it',      @PW, 'student', 'Lorenzo',    'Bianchi'),
('s.ferrari@seed.unime.it',      @PW, 'student', 'Sofia',      'Ferrari'),
('m.costa@seed.unime.it',        @PW, 'student', 'Matteo',     'Costa'),
('c.romano@seed.unime.it',       @PW, 'student', 'Chiara',     'Romano'),
('f.greco@seed.unime.it',        @PW, 'student', 'Francesco',  'Greco'),
('v.bruno@seed.unime.it',        @PW, 'student', 'Valentina',  'Bruno'),
('r.villa@seed.unime.it',        @PW, 'student', 'Riccardo',   'Villa'),
('e.ricci@seed.unime.it',        @PW, 'student', 'Elena',      'Ricci'),
('m.sanna@seed.unime.it',        @PW, 'student', 'Marco',      'Sanna'),
('a.rahman@seed.unime.it',       @PW, 'student', 'Aisha',      'Rahman'),
('d.esposito@seed.unime.it',     @PW, 'student', 'Davide',     'Esposito'),
('g.palmieri@seed.unime.it',     @PW, 'student', 'Giorgia',    'Palmieri'),
('n.papadopoulos@seed.unime.it', @PW, 'student', 'Nikolaos',   'Papadopoulos'),
('t.moretti@seed.unime.it',      @PW, 'student', 'Tommaso',    'Moretti'),
('b.conte@seed.unime.it',        @PW, 'student', 'Beatrice',   'Conte'),
('y.chen@seed.unime.it',         @PW, 'student', 'Yuxi',       'Chen'),
('l.ferraro@seed.unime.it',      @PW, 'student', 'Luca',      'Ferraro'),
('m.rizzo@seed.unime.it',        @PW, 'student', 'Martina',   'Rizzo'),
('o.haddad@seed.unime.it',       @PW, 'student', 'Omar',      'Haddad'),
('s.gallo@seed.unime.it',        @PW, 'student', 'Silvia',    'Gallo'),
('p.colombo@seed.unime.it',      @PW, 'student', 'Pietro',    'Colombo'),
('a.popescu@seed.unime.it',      @PW, 'student', 'Ana',       'Popescu'),
('j.park@seed.unime.it',         @PW, 'student', 'Jin',       'Park'),
('d.fontana@seed.unime.it',      @PW, 'student', 'Davide',    'Fontana'),
('i.barbieri@seed.unime.it',     @PW, 'student', 'Irene',     'Barbieri'),
('n.caruso@seed.unime.it',       @PW, 'student', 'Noemi',     'Caruso'),
('c.serra@seed.unime.it',        @PW, 'student', 'Carlotta',  'Serra'),
('a.vitale@seed.unime.it',       @PW, 'student', 'Andrea',    'Vitale');

INSERT INTO students
    (user_id, registration_status, matricola, program, enrollment_year, total_cfu, gpa, competency_description)
VALUES

((SELECT id FROM users WHERE email='a.russo@seed.unime.it'), 'approved',
 '563901', 'Informatica (L-31)', 2023, 156, 29.4,
 'Final-year CS student passionate about machine learning and its applications in computer vision. Completed a summer research project at MIFT on efficient training of ViT (Vision Transformer) models for medical imaging. Comfortable with PyTorch, JAX, and CUDA basics. Strong mathematical foundation in linear algebra and probability. Fluent English (C1), currently learning German. Open to relocation. Portfolio includes an image-classification project reproducing a 2022 NeurIPS paper, a Kaggle top-15% finish on the RSNA pneumonia detection challenge, and a personal blog documenting paper-reading notes.'),

((SELECT id FROM users WHERE email='g.marino@seed.unime.it'), 'approved',
 '563902', 'Informatica (L-31)', 2023, 150, 28.7,
 'Full-stack developer with three years of self-directed side-project experience. Built and maintains a moderation dashboard for a Discord community with 15,000+ active users, using React on the frontend, Node.js with Express on the backend, PostgreSQL, and deployed to Fly.io. Interned briefly at a Palermo web agency last summer working on a WordPress-to-headless migration. Enjoys clean API design, readable code, and thoughtful database schemas. Strong grasp of REST, learning gRPC. Portfolio at giuliamarino.dev.'),

((SELECT id FROM users WHERE email='l.bianchi@seed.unime.it'), 'approved',
 '563903', 'Informatica (L-31)', 2023, 148, 27.9,
 'Cybersecurity enthusiast active in the community. Top-500 Italy on HackTheBox, plays with the local CTF team "ScyllaSec" (regional finalist 2024). Familiar with the OWASP Top 10, Burp Suite Professional, and modern static analysis tools including Semgrep and CodeQL. Recently completed the Portswigger Web Security Academy end-to-end. Interested in offensive security roles and red-team internships but also curious about DevSecOps as a career direction. Comfortable in Linux, Bash, Python for tooling; picking up Rust.'),

((SELECT id FROM users WHERE email='s.ferrari@seed.unime.it'), 'approved',
 '563904', 'Informatica (L-31)', 2023, 154, 29.8,
 'Statistically minded — strong background in probability, linear algebra, and Bayesian methods. Contributed to a public health data analysis project examining Covid-19 hospitalisation trends in Sicily as an undergraduate research assistant. Comfortable with R, pandas, scikit-learn, and PyMC. Interested in causal inference, applied econometrics, and interpretable machine learning. Thesis planned on interpretable ML for clinical decision support under Prof. Longo.'),

((SELECT id FROM users WHERE email='m.costa@seed.unime.it'), 'approved',
 '563905', 'Informatica (L-31)', 2023, 144, 27.2,
 'Mobile-first developer. Published two Android apps: a study-timer with over 8,000 installs and a Sicilian dialect phrasebook with 2,000 installs. Strong Kotlin (coroutines, Jetpack Compose), comfortable with SwiftUI for iOS side projects. Interested in cross-platform tooling (Flutter, Kotlin Multiplatform) and the intersection with on-device ML (TFLite, Core ML). Would love an internship on a real consumer product with a large user base.'),

((SELECT id FROM users WHERE email='c.romano@seed.unime.it'), 'approved',
 '563906', 'Informatica (L-31)', 2023, 152, 28.5,
 'DevOps and cloud-focused engineer. AWS Cloud Practitioner certified, currently studying for Solutions Architect Associate. Runs a home lab with a three-node k3s Kubernetes cluster hosting a dozen self-hosted services (Nextcloud, Grafana, Prometheus, Vaultwarden). Comfortable with Docker, Terraform, GitHub Actions, and Ansible. Contributed a small Prometheus exporter to an open-source project. Career direction: cloud-native infrastructure, SRE, or platform engineering.'),

((SELECT id FROM users WHERE email='f.greco@seed.unime.it'), 'approved',
 '563907', 'Informatica (L-31)', 2023, 149, 28.1,
 'Systems programmer at heart. Contributed to a Rust-based key-value store as part of a group project on GitHub (300+ stars). Solid C fundamentals, worked through Crafting Interpreters in C and Operating Systems: Three Easy Pieces cover to cover. Interested in databases, distributed systems, or compiler-adjacent work. Reads systems papers for fun; recent reads: Aurora, Spanner, the CRDT survey. Careful about writing well-tested code — has strong opinions on property-based testing.'),

((SELECT id FROM users WHERE email='v.bruno@seed.unime.it'), 'approved',
 '563908', 'Informatica (L-31)', 2023, 141, 26.8,
 'Game development focus. Ships games regularly on itch.io — most recent release is a puzzle platformer with a physics-based rope mechanic that has around 1,200 downloads. Comfortable with Unity, C#, and shader programming in HLSL. Learning Unreal 5 and Blueprints. Also interested in real-time graphics research: has read through the first half of Real-Time Rendering (4th ed.) and is playing with Vulkan basics. Weaker on backend/data topics but eager to learn.'),

((SELECT id FROM users WHERE email='r.villa@seed.unime.it'), 'approved',
 '563909', 'Informatica (L-31)', 2023, 147, 27.5,
 'Enterprise Java developer profile. Interned last summer at a Messina IT services firm working on a Spring Boot microservices platform for a regional healthcare provider — real production code, code reviews, on-call shadowing in month three. Comfortable with JPA/Hibernate, Kafka basics, JUnit 5, and PostgreSQL query tuning. Interested in fintech, healthtech, or any large-scale JVM shop with strong engineering discipline.'),

((SELECT id FROM users WHERE email='e.ricci@seed.unime.it'), 'approved',
 '563910', 'Informatica (L-31)', 2023, 145, 27.8,
 'Frontend engineer with a designer''s eye. Strong React and TypeScript, uses Figma daily, understands accessibility (WCAG 2.1 AA compliance). Built a Chrome extension for restaurant menu translation used by around 4,000 weekly users, monetised via a small Ko-fi. Interested in design systems, developer-experience tooling, and the frontend performance rabbit hole (Core Web Vitals, bundle size budgets, prerendering strategies). Portfolio at elenaricci.design.'),

((SELECT id FROM users WHERE email='m.sanna@seed.unime.it'), 'approved',
 '563911', 'Informatica (L-31)', 2023, 140, 26.5,
 'Interested in blockchain and distributed consensus, but with a critical eye. Wrote a naive Raft implementation in Go as a distributed systems course project — the exercise convinced him consensus is genuinely hard. Has deployed toy Solidity contracts on the Sepolia testnet. Curious about zero-knowledge proofs and MEV, but more interested in the underlying distributed systems and cryptography than in speculative token use cases. Aware the space has serious hype problems.'),

((SELECT id FROM users WHERE email='a.rahman@seed.unime.it'), 'approved',
 '563912', 'Informatica (L-31)', 2023, 155, 29.6,
 'International transfer student from Dhaka. Strong bioinformatics angle — worked on a summer research project applying transformer-based models to protein sequence data at BRAC University before transferring to Messina. Comfortable with the Python scientific stack (numpy, scipy, biopython), scikit-learn, and PyTorch for deep learning. Real appetite for reading ML research papers; keeps a paper-a-week reading routine. Would love an ML research internship, ideally something touching health, biology, or NLP.'),

((SELECT id FROM users WHERE email='d.esposito@seed.unime.it'), 'approved',
 '563913', 'Informatica (L-31)', 2023, 138, 24.7,
 'Generalist student still finding his direction. Enjoyed the databases course most; least confident on mathematics-heavy topics. Reliable, curious, and honest about what he doesn''t know yet — has been building a small technical blog on Astro to force himself to write about what he learns. Open to a broad range of internships and would benefit from a mentor-heavy environment where he can get regular feedback.'),

((SELECT id FROM users WHERE email='g.palmieri@seed.unime.it'), 'approved',
 '563914', 'Informatica (L-31)', 2023, 146, 28.3,
 'Human-computer interaction focus with a strong social-impact motivation. Volunteers with a local Messina NGO redesigning their online donation flow — ran usability testing with eight elderly users and delivered a Figma prototype that reduced task-completion time by 40 percent. Comfortable with React and Tailwind CSS on the implementation side. Curious about voice interfaces, AR/VR interaction paradigms, and accessibility engineering.'),

((SELECT id FROM users WHERE email='n.papadopoulos@seed.unime.it'), 'approved',
 '563915', 'Informatica (L-31)', 2023, 151, 28.9,
 'Erasmus student from Thessaloniki, now finishing his degree in Messina. Robotics and computer vision background — spent a summer at the AUTH robotics lab in Greece working on visual SLAM for indoor drones. Strong C++, comfortable with ROS 2, familiar with OpenCV and PyTorch. Interested in autonomous systems, industrial robotics, or CV-heavy startup roles. Reads robotics papers weekly and follows the RSS conference.'),

((SELECT id FROM users WHERE email='t.moretti@seed.unime.it'), 'approved',
 '563916', 'Informatica (L-31)', 2023, 143, 26.9,
 'Backend developer with a growing interest in data engineering. Interned two summers ago at a small Bologna e-commerce shop, worked on order-fulfilment pipelines in Python. Comfortable with SQL query design, has read Designing Data-Intensive Applications end to end. Wants to move toward proper data engineering roles — Airflow, Spark, columnar storage. Also enjoys writing careful documentation and thinks about API versioning strategies more than most third-year students do.'),

((SELECT id FROM users WHERE email='b.conte@seed.unime.it'), 'approved',
 '563917', 'Informatica (L-31)', 2023, 148, 29.0,
 'Applied ML student with an eye on production concerns. Completed the fast.ai course and Coursera''s ML Ops specialization on her own initiative. Interested in the boring but important parts of ML: monitoring, drift detection, feature stores, reproducibility. Contributed a small documentation improvement to scikit-learn. Currently doing a small side project deploying a movie recommender to a personal VPS with proper logging and A/B test infrastructure.'),

((SELECT id FROM users WHERE email='y.chen@seed.unime.it'), 'approved',
 '563918', 'Informatica (L-31)', 2023, 153, 29.2,
 'International student from Shanghai, transferred in her second year. Strong quantitative background — competed in the Chinese Mathematical Olympiad in high school. Interested in the intersection of algorithms, optimisation, and finance. Comfortable in C++ (competitive-programming style), Python, and has been learning KDB+/q on the side. Would love a quant-adjacent internship or an algorithms-heavy engineering role. Fluent English and Italian.'),

((SELECT id FROM users WHERE email='l.ferraro@seed.unime.it'), 'approved',
 '563919', 'Informatica (L-31)', 2023, 147, 28.2,
 'Backend developer most at home on the JVM. Built the order-processing service for a family logistics business in Spring Boot, handling around 400 shipments a day against PostgreSQL, and still maintains it. Comfortable with Hibernate, Flyway migrations, and integration tests that actually run in CI. Spent last summer learning Kafka properly after a nightly batch job kept falling over, and rewrote the reconciliation as a streaming consumer. Interested in payments, logistics, or anywhere correctness matters more than novelty. Reads about idempotency and exactly-once delivery for fun.'),

((SELECT id FROM users WHERE email='m.rizzo@seed.unime.it'), 'approved',
 '563920', 'Informatica (L-31)', 2023, 152, 29.1,
 'Data analyst who likes the unglamorous half of the job. Spent a year as a working student at a Catania retail group cleaning point-of-sale exports nobody else would touch, and built the weekly margin dashboard the buying team still uses. Strong SQL including window functions and reading query plans; comfortable in pandas and happy in a notebook. Built an Airflow pipeline that replaced a chain of spreadsheets. Interested in analytics engineering. Believes most dashboards fail because nobody checked the grain of the table.'),

((SELECT id FROM users WHERE email='o.haddad@seed.unime.it'), 'approved',
 '563921', 'Informatica (L-31)', 2023, 141, 27.6,
 'Networks and cloud infrastructure. Holds CCNA, earned while running the student association network across two campus buildings including VLAN segmentation and a captive portal. Moved that setup into Google Cloud as a learning exercise and documented the whole migration publicly. Comfortable with Terraform, Linux, and reading packet captures without flinching. Interested in cloud networking, platform work, or an SRE track. Trilingual: Arabic, Italian, English. Prefers infrastructure he can reason about over infrastructure that is merely clever.'),

((SELECT id FROM users WHERE email='s.gallo@seed.unime.it'), 'approved',
 '563922', 'Informatica (L-31)', 2023, 138, 27.1,
 'Quality engineering, chosen deliberately rather than fallen into. Wrote the end-to-end suite for a university group project in Playwright and cut the regression cycle from a day of clicking to eleven minutes. Interested in test design, property-based testing, and the question of what a test is actually evidence of. Comfortable with pytest, Selenium, and GitHub Actions; has started reading about mutation testing. Wants a team that treats QA as engineering rather than as a gate bolted on at the end.'),

((SELECT id FROM users WHERE email='p.colombo@seed.unime.it'), 'approved',
 '563923', 'Informatica (L-31)', 2023, 134, 26.8,
 'Embedded and IoT, mostly self-taught through a long run of projects. Built a soil-moisture monitoring network for a relative''s vineyard near Marsala: eleven ESP32 nodes over LoRa reporting into a Raspberry Pi gateway, running unattended for two seasons. Comfortable in C on microcontrollers, careful about power budgets and watchdog timers. Picking up Rust for embedded work. Interested in agritech, industrial sensing, or robotics. Learned more from the nodes that died in the field than from the ones that worked.'),

((SELECT id FROM users WHERE email='a.popescu@seed.unime.it'), 'approved',
 '563924', 'Informatica (L-31)', 2023, 149, 28.9,
 'Frontend engineer with a real interest in accessibility. Rebuilt a Messina volunteering association site in React and TypeScript and took it from unusable with a screen reader to WCAG AA, which taught her more about semantics than any course had. Strong CSS including layout and animation; comfortable with component testing and design systems. Interested in product work where design and engineering sit close together. Argues that accessibility work improves the interface for everyone, and has the before-and-after numbers to back it.'),

((SELECT id FROM users WHERE email='j.park@seed.unime.it'), 'approved',
 '563925', 'Informatica (L-31)', 2023, 155, 29.5,
 'Natural language processing, with a linguistics habit underneath it. Wrote an undergraduate thesis on named-entity recognition for historical Sicilian archive documents, where the hard part was that the entities predate modern spelling. Comfortable with HuggingFace transformers, spaCy, and the evaluation side that people skip. Built a small retrieval system over the university regulations that answers questions with the paragraph it used. Interested in applied NLP or information retrieval. Korean, English, Italian.'),

((SELECT id FROM users WHERE email='d.fontana@seed.unime.it'), 'approved',
 '563926', 'Informatica (L-31)', 2023, 136, 27.3,
 'Robotics, approached from the software side. Spent two years with the university robotics group building an autonomous rover for a student competition, owning the navigation stack in ROS 2 and the sensor fusion between wheel odometry and a cheap IMU. Comfortable with C++ and Python, SLAM concepts, and the gap between a simulator that works and a robot that does not. Interested in industrial automation, warehouse robotics, or autonomous systems. Keeps a log of every failure mode the rover found on carpet.'),

((SELECT id FROM users WHERE email='i.barbieri@seed.unime.it'), 'approved',
 '563927', 'Informatica (L-31)', 2023, 150, 29.0,
 'Fascinated by what happens underneath the query. Worked through a database internals course on her own time, implementing a B-tree and a simple write-ahead log in Go to understand them properly. Strong on indexing strategy, transaction isolation levels, and explaining why a query plan chose a sequential scan. Comfortable with PostgreSQL and MySQL at the configuration level, not only the SQL level. Interested in data infrastructure or a platform team that owns the datastore. Thesis planned on index selection under mixed workloads.'),

((SELECT id FROM users WHERE email='n.caruso@seed.unime.it'), 'approved',
 '563928', 'Informatica (L-31)', 2023, 144, 28.0,
 'Digital forensics and incident response. Completed a forensics course sequence and practises on public disk and memory images, writing up each one as if it were a real case report. Comfortable with Autopsy, Volatility, and timeline analysis; careful about chain of custody and about what the evidence does not show. Interested in the investigative side of security rather than offensive work. Considering a path towards private incident response. Writes clearly, which in this field is half the job.'),

((SELECT id FROM users WHERE email='c.serra@seed.unime.it'), 'approved',
 '563929', 'Informatica (L-31)', 2023, 153, 29.3,
 'Health informatics, with a clinician in the family keeping her honest about what hospitals actually need. Worked on a student project digitising a ward handover process, which meant reading HL7 and FHIR properly and discovering that the data model is the easy part next to the workflow. Comfortable with Python, SQL, and the privacy constraints the domain carries. Interested in clinical data platforms or health analytics. Believes a system that doctors route around has failed regardless of its uptime.'),

((SELECT id FROM users WHERE email='a.vitale@seed.unime.it'), 'approved',
 '563930', 'Informatica (L-31)', 2023, 131, 26.5,
 'Reliability and observability, learned by running the infrastructure for a student game-server community of around 600 people. Set up Prometheus and Grafana after one too many outages discovered by angry users rather than by monitoring, and wrote the runbooks nobody asked for. Comfortable with Docker, Linux, and alerting that does not cry wolf. Interested in SRE or platform engineering. Holds that an alert nobody acts on is worse than no alert, and has the pager history to argue it.');


-- ============================================================================
-- ACADEMIC RECORDS — realistic Italian curriculum with /30 grades
-- ============================================================================

INSERT INTO academic_records (student_id, exam_name, cfu, grade, exam_date)
SELECT s.id, x.exam_name, x.cfu, x.grade, x.exam_date
FROM students s
JOIN users u ON u.id = s.user_id
JOIN (
    -- Alessandro Russo (ML/CV top student)
    SELECT 'a.russo@seed.unime.it' AS em, 'Programmazione I'          AS exam_name, 9 AS cfu, '30' AS grade, '2024-02-10' AS exam_date UNION ALL
    SELECT 'a.russo@seed.unime.it',       'Algoritmi e Strutture Dati',  12,     '30',   '2024-06-15' UNION ALL
    SELECT 'a.russo@seed.unime.it',       'Analisi Matematica I',         9,     '29',   '2024-02-05' UNION ALL
    SELECT 'a.russo@seed.unime.it',       'Intelligenza Artificiale',    12,     '30L',  '2025-06-20' UNION ALL
    SELECT 'a.russo@seed.unime.it',       'Machine Learning',             9,     '30',   '2025-09-12' UNION ALL
    SELECT 'a.russo@seed.unime.it',       'Basi di Dati',                 9,     '28',   '2024-09-10' UNION ALL

    -- Giulia Marino (full-stack)
    SELECT 'g.marino@seed.unime.it',      'Programmazione I',             9,     '29',   '2024-02-14' UNION ALL
    SELECT 'g.marino@seed.unime.it',      'Programmazione ad Oggetti',    9,     '30',   '2024-06-20' UNION ALL
    SELECT 'g.marino@seed.unime.it',      'Basi di Dati',                 9,     '29',   '2024-09-08' UNION ALL
    SELECT 'g.marino@seed.unime.it',      'Ingegneria del Software',     12,     '28',   '2025-06-25' UNION ALL
    SELECT 'g.marino@seed.unime.it',      'Reti di Calcolatori',          9,     '28',   '2025-02-10' UNION ALL

    -- Lorenzo Bianchi (cybersec)
    SELECT 'l.bianchi@seed.unime.it',     'Programmazione I',             9,     '27',   '2024-02-16' UNION ALL
    SELECT 'l.bianchi@seed.unime.it',     'Sistemi Operativi',           12,     '29',   '2025-02-14' UNION ALL
    SELECT 'l.bianchi@seed.unime.it',     'Reti di Calcolatori',          9,     '30',   '2025-06-10' UNION ALL
    SELECT 'l.bianchi@seed.unime.it',     'Sicurezza Informatica',        9,     '30L',  '2025-09-15' UNION ALL
    SELECT 'l.bianchi@seed.unime.it',     'Crittografia',                 6,     '28',   '2025-06-28' UNION ALL

    -- Sofia Ferrari (data science top student)
    SELECT 's.ferrari@seed.unime.it',     'Analisi Matematica I',         9,     '30L',  '2024-02-08' UNION ALL
    SELECT 's.ferrari@seed.unime.it',     'Analisi Matematica II',        9,     '30',   '2024-06-12' UNION ALL
    SELECT 's.ferrari@seed.unime.it',     'Calcolo delle Probabilità',    9,     '30L',  '2025-02-05' UNION ALL
    SELECT 's.ferrari@seed.unime.it',     'Statistica',                   9,     '30',   '2025-06-15' UNION ALL
    SELECT 's.ferrari@seed.unime.it',     'Machine Learning',             9,     '29',   '2025-09-08' UNION ALL

    -- Matteo Costa (mobile)
    SELECT 'm.costa@seed.unime.it',       'Programmazione I',             9,     '26',   '2024-02-18' UNION ALL
    SELECT 'm.costa@seed.unime.it',       'Programmazione ad Oggetti',    9,     '28',   '2024-06-22' UNION ALL
    SELECT 'm.costa@seed.unime.it',       'Interazione Uomo-Macchina',    6,     '29',   '2025-06-08' UNION ALL
    SELECT 'm.costa@seed.unime.it',       'Ingegneria del Software',     12,     '26',   '2025-06-25' UNION ALL

    -- Chiara Romano (DevOps)
    SELECT 'c.romano@seed.unime.it',      'Sistemi Operativi',           12,     '29',   '2025-02-12' UNION ALL
    SELECT 'c.romano@seed.unime.it',      'Reti di Calcolatori',          9,     '29',   '2025-06-14' UNION ALL
    SELECT 'c.romano@seed.unime.it',      'Sistemi Distribuiti',          9,     '28',   '2025-09-20' UNION ALL
    SELECT 'c.romano@seed.unime.it',      'Ingegneria del Software',     12,     '28',   '2025-06-26' UNION ALL

    -- Francesco Greco (systems)
    SELECT 'f.greco@seed.unime.it',       'Programmazione I',             9,     '30',   '2024-02-11' UNION ALL
    SELECT 'f.greco@seed.unime.it',       'Sistemi Operativi',           12,     '30L',  '2025-02-15' UNION ALL
    SELECT 'f.greco@seed.unime.it',       'Algoritmi e Strutture Dati',  12,     '28',   '2024-06-18' UNION ALL
    SELECT 'f.greco@seed.unime.it',       'Basi di Dati',                 9,     '29',   '2024-09-12' UNION ALL

    -- Valentina Bruno (gamedev)
    SELECT 'v.bruno@seed.unime.it',       'Programmazione ad Oggetti',    9,     '27',   '2024-06-24' UNION ALL
    SELECT 'v.bruno@seed.unime.it',       'Computer Grafica',             9,     '29',   '2025-06-22' UNION ALL
    SELECT 'v.bruno@seed.unime.it',       'Interazione Uomo-Macchina',    6,     '27',   '2025-02-08' UNION ALL

    -- Riccardo Villa (Java/Spring)
    SELECT 'r.villa@seed.unime.it',       'Programmazione ad Oggetti',    9,     '28',   '2024-06-20' UNION ALL
    SELECT 'r.villa@seed.unime.it',       'Basi di Dati',                 9,     '27',   '2024-09-14' UNION ALL
    SELECT 'r.villa@seed.unime.it',       'Ingegneria del Software',     12,     '27',   '2025-06-26' UNION ALL

    -- Elena Ricci (frontend)
    SELECT 'e.ricci@seed.unime.it',       'Interazione Uomo-Macchina',    6,     '30',   '2025-02-06' UNION ALL
    SELECT 'e.ricci@seed.unime.it',       'Programmazione ad Oggetti',    9,     '28',   '2024-06-21' UNION ALL
    SELECT 'e.ricci@seed.unime.it',       'Ingegneria del Software',     12,     '28',   '2025-06-24' UNION ALL

    -- Marco Sanna (blockchain)
    SELECT 'm.sanna@seed.unime.it',       'Sistemi Distribuiti',          9,     '27',   '2025-09-18' UNION ALL
    SELECT 'm.sanna@seed.unime.it',       'Crittografia',                 6,     '26',   '2025-06-30' UNION ALL
    SELECT 'm.sanna@seed.unime.it',       'Algoritmi e Strutture Dati',  12,     '26',   '2024-06-19' UNION ALL

    -- Aisha Rahman (bio ML)
    SELECT 'a.rahman@seed.unime.it',      'Analisi Matematica I',         9,     '30',   '2024-02-09' UNION ALL
    SELECT 'a.rahman@seed.unime.it',      'Machine Learning',             9,     '30',   '2025-09-11' UNION ALL
    SELECT 'a.rahman@seed.unime.it',      'Intelligenza Artificiale',    12,     '30L',  '2025-06-19' UNION ALL
    SELECT 'a.rahman@seed.unime.it',      'Statistica',                   9,     '29',   '2025-06-16' UNION ALL

    -- Davide Esposito (weaker generalist)
    SELECT 'd.esposito@seed.unime.it',    'Programmazione I',             9,     '22',   '2024-06-20' UNION ALL
    SELECT 'd.esposito@seed.unime.it',    'Basi di Dati',                 9,     '26',   '2024-09-16' UNION ALL
    SELECT 'd.esposito@seed.unime.it',    'Analisi Matematica I',         9,     '20',   '2024-09-05' UNION ALL
    SELECT 'd.esposito@seed.unime.it',    'Ingegneria del Software',     12,     '24',   '2025-09-28' UNION ALL

    -- Giorgia Palmieri (HCI)
    SELECT 'g.palmieri@seed.unime.it',    'Interazione Uomo-Macchina',    6,     '30L',  '2025-02-07' UNION ALL
    SELECT 'g.palmieri@seed.unime.it',    'Ingegneria del Software',     12,     '29',   '2025-06-25' UNION ALL
    SELECT 'g.palmieri@seed.unime.it',    'Programmazione ad Oggetti',    9,     '28',   '2024-06-22' UNION ALL

    -- Nikolaos Papadopoulos (robotics/CV)
    SELECT 'n.papadopoulos@seed.unime.it','Computer Grafica',             9,     '29',   '2025-06-21' UNION ALL
    SELECT 'n.papadopoulos@seed.unime.it','Sistemi Operativi',           12,     '29',   '2025-02-13' UNION ALL
    SELECT 'n.papadopoulos@seed.unime.it','Intelligenza Artificiale',    12,     '28',   '2025-06-19' UNION ALL

    -- Tommaso Moretti (backend/data eng)
    SELECT 't.moretti@seed.unime.it',     'Basi di Dati',                 9,     '28',   '2024-09-10' UNION ALL
    SELECT 't.moretti@seed.unime.it',     'Programmazione ad Oggetti',    9,     '26',   '2024-06-23' UNION ALL
    SELECT 't.moretti@seed.unime.it',     'Ingegneria del Software',     12,     '27',   '2025-06-27' UNION ALL

    -- Beatrice Conte (applied ML/MLOps)
    SELECT 'b.conte@seed.unime.it',       'Machine Learning',             9,     '30',   '2025-09-09' UNION ALL
    SELECT 'b.conte@seed.unime.it',       'Statistica',                   9,     '29',   '2025-06-17' UNION ALL
    SELECT 'b.conte@seed.unime.it',       'Ingegneria del Software',     12,     '29',   '2025-06-25' UNION ALL
    SELECT 'b.conte@seed.unime.it',       'Basi di Dati',                 9,     '28',   '2024-09-11' UNION ALL

    -- Yuxi Chen (algorithms/quant)
    SELECT 'y.chen@seed.unime.it',        'Algoritmi e Strutture Dati',  12,     '30L',  '2024-06-16' UNION ALL
    SELECT 'y.chen@seed.unime.it',        'Analisi Matematica I',         9,     '30',   '2024-02-07' UNION ALL
    SELECT 'y.chen@seed.unime.it',        'Analisi Matematica II',        9,     '30',   '2024-06-13' UNION ALL
    SELECT 'y.chen@seed.unime.it',        'Calcolo delle Probabilità',    9,     '30L',  '2025-02-06' UNION ALL
    SELECT 'y.chen@seed.unime.it',        'Ricerca Operativa',            9,     '30',   '2025-06-11' UNION ALL

    SELECT 'l.ferraro@seed.unime.it',               'Programmazione I',               9,     '28',   '2024-02-12' UNION ALL
    SELECT 'l.ferraro@seed.unime.it',               'Programmazione ad Oggetti',      9,     '30',   '2024-06-18' UNION ALL
    SELECT 'l.ferraro@seed.unime.it',               'Basi di Dati',                   9,     '30',   '2024-09-09' UNION ALL
    SELECT 'l.ferraro@seed.unime.it',               'Ingegneria del Software',       12,     '28',   '2025-02-14' UNION ALL
    SELECT 'l.ferraro@seed.unime.it',               'Sistemi Distribuiti',            9,     '27',   '2025-06-24' UNION ALL
    SELECT 'm.rizzo@seed.unime.it',                 'Programmazione I',               9,     '29',   '2024-02-10' UNION ALL
    SELECT 'm.rizzo@seed.unime.it',                 'Statistica',                     9,     '30L',  '2024-06-11' UNION ALL
    SELECT 'm.rizzo@seed.unime.it',                 'Calcolo delle Probabilità',      9,     '30',   '2024-09-16' UNION ALL
    SELECT 'm.rizzo@seed.unime.it',                 'Basi di Dati',                   9,     '30L',  '2024-09-09' UNION ALL
    SELECT 'm.rizzo@seed.unime.it',                 'Ricerca Operativa',              9,     '28',   '2025-02-18' UNION ALL
    SELECT 'o.haddad@seed.unime.it',                'Programmazione I',               9,     '27',   '2024-02-12' UNION ALL
    SELECT 'o.haddad@seed.unime.it',                'Reti di Calcolatori',           12,     '30L',  '2024-06-25' UNION ALL
    SELECT 'o.haddad@seed.unime.it',                'Sistemi Operativi',             12,     '28',   '2024-09-18' UNION ALL
    SELECT 'o.haddad@seed.unime.it',                'Sistemi Distribuiti',            9,     '28',   '2025-06-24' UNION ALL
    SELECT 'o.haddad@seed.unime.it',                'Sicurezza Informatica',          9,     '26',   '2025-02-20' UNION ALL
    SELECT 's.gallo@seed.unime.it',                 'Programmazione I',               9,     '26',   '2024-02-12' UNION ALL
    SELECT 's.gallo@seed.unime.it',                 'Programmazione ad Oggetti',      9,     '28',   '2024-06-18' UNION ALL
    SELECT 's.gallo@seed.unime.it',                 'Ingegneria del Software',       12,     '30',   '2025-02-14' UNION ALL
    SELECT 's.gallo@seed.unime.it',                 'Basi di Dati',                   9,     '27',   '2024-09-09' UNION ALL
    SELECT 's.gallo@seed.unime.it',                 'Interazione Uomo-Macchina',      6,     '28',   '2025-06-10' UNION ALL
    SELECT 'p.colombo@seed.unime.it',               'Programmazione I',               9,     '27',   '2024-02-12' UNION ALL
    SELECT 'p.colombo@seed.unime.it',               'Programmazione ad Oggetti',      9,     '29',   '2024-06-14' UNION ALL
    SELECT 'p.colombo@seed.unime.it',               'Sistemi Operativi',             12,     '26',   '2024-09-18' UNION ALL
    SELECT 'p.colombo@seed.unime.it',               'Reti di Calcolatori',           12,     '26',   '2025-02-26' UNION ALL
    SELECT 'p.colombo@seed.unime.it',               'Analisi Matematica I',           9,     '25',   '2024-02-05' UNION ALL
    SELECT 'a.popescu@seed.unime.it',               'Programmazione I',               9,     '29',   '2024-02-10' UNION ALL
    SELECT 'a.popescu@seed.unime.it',               'Interazione Uomo-Macchina',      6,     '30L',  '2025-06-10' UNION ALL
    SELECT 'a.popescu@seed.unime.it',               'Computer Grafica',               9,     '29',   '2025-02-11' UNION ALL
    SELECT 'a.popescu@seed.unime.it',               'Ingegneria del Software',       12,     '29',   '2025-02-14' UNION ALL
    SELECT 'a.popescu@seed.unime.it',               'Basi di Dati',                   9,     '28',   '2024-09-09' UNION ALL
    SELECT 'j.park@seed.unime.it',                  'Programmazione I',               9,     '30',   '2024-02-10' UNION ALL
    SELECT 'j.park@seed.unime.it',                  'Intelligenza Artificiale',      12,     '30L',  '2025-06-20' UNION ALL
    SELECT 'j.park@seed.unime.it',                  'Machine Learning',               9,     '30',   '2025-09-12' UNION ALL
    SELECT 'j.park@seed.unime.it',                  'Statistica',                     9,     '29',   '2024-06-11' UNION ALL
    SELECT 'j.park@seed.unime.it',                  'Algoritmi e Strutture Dati',    12,     '29',   '2024-06-15' UNION ALL
    SELECT 'd.fontana@seed.unime.it',               'Programmazione I',               9,     '27',   '2024-02-12' UNION ALL
    SELECT 'd.fontana@seed.unime.it',               'Sistemi Operativi',             12,     '27',   '2024-09-18' UNION ALL
    SELECT 'd.fontana@seed.unime.it',               'Analisi Matematica II',          9,     '26',   '2024-09-24' UNION ALL
    SELECT 'd.fontana@seed.unime.it',               'Ricerca Operativa',              9,     '28',   '2025-02-18' UNION ALL
    SELECT 'd.fontana@seed.unime.it',               'Intelligenza Artificiale',      12,     '28',   '2025-06-20' UNION ALL
    SELECT 'i.barbieri@seed.unime.it',              'Programmazione I',               9,     '30',   '2024-02-10' UNION ALL
    SELECT 'i.barbieri@seed.unime.it',              'Basi di Dati',                   9,     '30L',  '2024-09-09' UNION ALL
    SELECT 'i.barbieri@seed.unime.it',              'Algoritmi e Strutture Dati',    12,     '30',   '2024-06-15' UNION ALL
    SELECT 'i.barbieri@seed.unime.it',              'Sistemi Operativi',             12,     '29',   '2024-09-18' UNION ALL
    SELECT 'i.barbieri@seed.unime.it',              'Sistemi Distribuiti',            9,     '28',   '2025-06-24' UNION ALL
    SELECT 'n.caruso@seed.unime.it',                'Programmazione I',               9,     '28',   '2024-02-12' UNION ALL
    SELECT 'n.caruso@seed.unime.it',                'Sicurezza Informatica',          9,     '30',   '2025-02-20' UNION ALL
    SELECT 'n.caruso@seed.unime.it',                'Crittografia',                   9,     '28',   '2025-06-17' UNION ALL
    SELECT 'n.caruso@seed.unime.it',                'Sistemi Operativi',             12,     '27',   '2024-09-18' UNION ALL
    SELECT 'n.caruso@seed.unime.it',                'Reti di Calcolatori',           12,     '28',   '2024-06-25' UNION ALL
    SELECT 'c.serra@seed.unime.it',                 'Programmazione I',               9,     '30',   '2024-02-10' UNION ALL
    SELECT 'c.serra@seed.unime.it',                 'Basi di Dati',                   9,     '30',   '2024-09-09' UNION ALL
    SELECT 'c.serra@seed.unime.it',                 'Statistica',                     9,     '29',   '2024-06-11' UNION ALL
    SELECT 'c.serra@seed.unime.it',                 'Ingegneria del Software',       12,     '30L',  '2025-02-14' UNION ALL
    SELECT 'c.serra@seed.unime.it',                 'Interazione Uomo-Macchina',      6,     '29',   '2025-06-10' UNION ALL
    SELECT 'a.vitale@seed.unime.it',                'Programmazione I',               9,     '26',   '2024-02-19' UNION ALL
    SELECT 'a.vitale@seed.unime.it',                'Sistemi Operativi',             12,     '27',   '2024-09-18' UNION ALL
    SELECT 'a.vitale@seed.unime.it',                'Reti di Calcolatori',           12,     '26',   '2025-02-26' UNION ALL
    SELECT 'a.vitale@seed.unime.it',                'Sistemi Distribuiti',            9,     '27',   '2025-06-24' UNION ALL
    SELECT 'a.vitale@seed.unime.it',                'Basi di Dati',                   9,     '26',   '2024-09-09'
) x ON u.email = x.em;


-- ============================================================================
-- STUDENT SKILLS — proficiency per student
-- Skill names EXACTLY match the 002_esco.sql catalog names.
-- ============================================================================

INSERT INTO student_skills (student_id, skill_id, proficiency)
SELECT s.id, sk.id, x.proficiency
FROM students s
JOIN users u ON u.id = s.user_id
JOIN (
    -- Alessandro Russo — ML/CV
    SELECT 'a.russo@seed.unime.it' AS em, 'Python' AS sname, 'advanced' AS proficiency UNION ALL
    SELECT 'a.russo@seed.unime.it', 'PyTorch',              'advanced' UNION ALL
    SELECT 'a.russo@seed.unime.it', 'Machine learning',     'advanced' UNION ALL
    SELECT 'a.russo@seed.unime.it', 'Deep learning',        'advanced' UNION ALL
    SELECT 'a.russo@seed.unime.it', 'Computer vision',      'intermediate' UNION ALL
    SELECT 'a.russo@seed.unime.it', 'Transformer models',   'intermediate' UNION ALL
    SELECT 'a.russo@seed.unime.it', 'Linear algebra',       'advanced' UNION ALL
    SELECT 'a.russo@seed.unime.it', 'Git',                  'intermediate' UNION ALL

    -- Giulia Marino — full-stack
    SELECT 'g.marino@seed.unime.it', 'JavaScript',          'advanced'     UNION ALL
    SELECT 'g.marino@seed.unime.it', 'TypeScript',          'intermediate' UNION ALL
    SELECT 'g.marino@seed.unime.it', 'React',               'advanced'     UNION ALL
    SELECT 'g.marino@seed.unime.it', 'Node.js',             'advanced'     UNION ALL
    SELECT 'g.marino@seed.unime.it', 'PostgreSQL',          'intermediate' UNION ALL
    SELECT 'g.marino@seed.unime.it', 'REST API development','advanced'     UNION ALL
    SELECT 'g.marino@seed.unime.it', 'HTML',                'advanced'     UNION ALL
    SELECT 'g.marino@seed.unime.it', 'CSS',                 'advanced'     UNION ALL
    SELECT 'g.marino@seed.unime.it', 'Git',                 'advanced'     UNION ALL
    SELECT 'g.marino@seed.unime.it', 'Docker',              'beginner'     UNION ALL

    -- Lorenzo Bianchi — cybersec
    SELECT 'l.bianchi@seed.unime.it', 'Python',                       'advanced'     UNION ALL
    SELECT 'l.bianchi@seed.unime.it', 'Linux system administration',  'advanced'     UNION ALL
    SELECT 'l.bianchi@seed.unime.it', 'Network security',             'advanced'     UNION ALL
    SELECT 'l.bianchi@seed.unime.it', 'Penetration testing',          'intermediate' UNION ALL
    SELECT 'l.bianchi@seed.unime.it', 'DevSecOps',                    'intermediate' UNION ALL
    SELECT 'l.bianchi@seed.unime.it', 'Cryptography',                 'intermediate' UNION ALL
    SELECT 'l.bianchi@seed.unime.it', 'OWASP',                        'intermediate' UNION ALL
    SELECT 'l.bianchi@seed.unime.it', 'SAST / static security testing','intermediate' UNION ALL
    SELECT 'l.bianchi@seed.unime.it', 'Bash / Shell scripting',       'advanced'     UNION ALL
    SELECT 'l.bianchi@seed.unime.it', 'Git',                          'intermediate' UNION ALL

    -- Sofia Ferrari — data science
    SELECT 's.ferrari@seed.unime.it', 'Python',              'advanced'     UNION ALL
    SELECT 's.ferrari@seed.unime.it', 'R',                   'advanced'     UNION ALL
    SELECT 's.ferrari@seed.unime.it', 'Statistical analysis','advanced'     UNION ALL
    SELECT 's.ferrari@seed.unime.it', 'Machine learning',    'intermediate' UNION ALL
    SELECT 's.ferrari@seed.unime.it', 'SQL',                 'intermediate' UNION ALL
    SELECT 's.ferrari@seed.unime.it', 'Data visualisation',  'advanced'     UNION ALL
    SELECT 's.ferrari@seed.unime.it', 'pandas',              'advanced'     UNION ALL
    SELECT 's.ferrari@seed.unime.it', 'NumPy',               'advanced'     UNION ALL
    SELECT 's.ferrari@seed.unime.it', 'Linear algebra',      'advanced'     UNION ALL
    SELECT 's.ferrari@seed.unime.it', 'Probability theory',  'advanced'     UNION ALL

    -- Matteo Costa — mobile
    SELECT 'm.costa@seed.unime.it', 'Kotlin',                'advanced'     UNION ALL
    SELECT 'm.costa@seed.unime.it', 'Android development',   'advanced'     UNION ALL
    SELECT 'm.costa@seed.unime.it', 'Swift',                 'intermediate' UNION ALL
    SELECT 'm.costa@seed.unime.it', 'iOS development',       'intermediate' UNION ALL
    SELECT 'm.costa@seed.unime.it', 'Java',                  'intermediate' UNION ALL
    SELECT 'm.costa@seed.unime.it', 'Git',                   'intermediate' UNION ALL
    SELECT 'm.costa@seed.unime.it', 'REST API development',  'intermediate' UNION ALL

    -- Chiara Romano — DevOps
    SELECT 'c.romano@seed.unime.it', 'AWS',                          'intermediate' UNION ALL
    SELECT 'c.romano@seed.unime.it', 'Docker',                       'advanced'     UNION ALL
    SELECT 'c.romano@seed.unime.it', 'Kubernetes',                   'intermediate' UNION ALL
    SELECT 'c.romano@seed.unime.it', 'Terraform',                    'intermediate' UNION ALL
    SELECT 'c.romano@seed.unime.it', 'GitHub Actions',               'advanced'     UNION ALL
    SELECT 'c.romano@seed.unime.it', 'CI/CD pipelines',              'advanced'     UNION ALL
    SELECT 'c.romano@seed.unime.it', 'Linux system administration',  'advanced'     UNION ALL
    SELECT 'c.romano@seed.unime.it', 'Bash / Shell scripting',       'advanced'     UNION ALL
    SELECT 'c.romano@seed.unime.it', 'Python',                       'intermediate' UNION ALL
    SELECT 'c.romano@seed.unime.it', 'Infrastructure as code',       'intermediate' UNION ALL

    -- Francesco Greco — systems
    SELECT 'f.greco@seed.unime.it', 'C',                             'advanced'     UNION ALL
    SELECT 'f.greco@seed.unime.it', 'Rust',                          'intermediate' UNION ALL
    SELECT 'f.greco@seed.unime.it', 'Linux system administration',   'advanced'     UNION ALL
    SELECT 'f.greco@seed.unime.it', 'Operating systems',             'advanced'     UNION ALL
    SELECT 'f.greco@seed.unime.it', 'Data structures',               'advanced'     UNION ALL
    SELECT 'f.greco@seed.unime.it', 'Algorithms',                    'advanced'     UNION ALL
    SELECT 'f.greco@seed.unime.it', 'SQL',                           'intermediate' UNION ALL
    SELECT 'f.greco@seed.unime.it', 'Distributed systems',           'intermediate' UNION ALL
    SELECT 'f.greco@seed.unime.it', 'Git',                           'advanced'     UNION ALL

    -- Valentina Bruno — gamedev
    SELECT 'v.bruno@seed.unime.it', 'C#',                            'advanced'     UNION ALL
    SELECT 'v.bruno@seed.unime.it', 'Object-oriented programming',   'intermediate' UNION ALL
    SELECT 'v.bruno@seed.unime.it', 'Git',                           'intermediate' UNION ALL

    -- Riccardo Villa — Java/Spring
    SELECT 'r.villa@seed.unime.it', 'Java',                  'advanced'     UNION ALL
    SELECT 'r.villa@seed.unime.it', 'Spring Framework',      'intermediate' UNION ALL
    SELECT 'r.villa@seed.unime.it', 'SQL',                   'advanced'     UNION ALL
    SELECT 'r.villa@seed.unime.it', 'PostgreSQL',            'intermediate' UNION ALL
    SELECT 'r.villa@seed.unime.it', 'REST API development',  'advanced'     UNION ALL
    SELECT 'r.villa@seed.unime.it', 'Unit testing',          'intermediate' UNION ALL
    SELECT 'r.villa@seed.unime.it', 'Git',                   'intermediate' UNION ALL
    SELECT 'r.villa@seed.unime.it', 'Docker',                'beginner'     UNION ALL

    -- Elena Ricci — frontend
    SELECT 'e.ricci@seed.unime.it', 'JavaScript',   'advanced'     UNION ALL
    SELECT 'e.ricci@seed.unime.it', 'TypeScript',   'intermediate' UNION ALL
    SELECT 'e.ricci@seed.unime.it', 'React',        'advanced'     UNION ALL
    SELECT 'e.ricci@seed.unime.it', 'HTML',         'advanced'     UNION ALL
    SELECT 'e.ricci@seed.unime.it', 'CSS',         'advanced'     UNION ALL
    SELECT 'e.ricci@seed.unime.it', 'Tailwind CSS', 'advanced'     UNION ALL
    SELECT 'e.ricci@seed.unime.it', 'Web accessibility',      'intermediate' UNION ALL
    SELECT 'e.ricci@seed.unime.it', 'Responsive web design',  'advanced'     UNION ALL
    SELECT 'e.ricci@seed.unime.it', 'Git',                    'intermediate' UNION ALL

    -- Marco Sanna — blockchain
    SELECT 'm.sanna@seed.unime.it', 'Go',                    'intermediate' UNION ALL
    SELECT 'm.sanna@seed.unime.it', 'Cryptography',          'intermediate' UNION ALL
    SELECT 'm.sanna@seed.unime.it', 'Distributed systems',   'intermediate' UNION ALL
    SELECT 'm.sanna@seed.unime.it', 'Git',                   'intermediate' UNION ALL

    -- Aisha Rahman — ML research
    SELECT 'a.rahman@seed.unime.it', 'Python',           'advanced'     UNION ALL
    SELECT 'a.rahman@seed.unime.it', 'PyTorch',          'intermediate' UNION ALL
    SELECT 'a.rahman@seed.unime.it', 'Machine learning', 'advanced'     UNION ALL
    SELECT 'a.rahman@seed.unime.it', 'Deep learning',    'intermediate' UNION ALL
    SELECT 'a.rahman@seed.unime.it', 'Natural language processing', 'intermediate' UNION ALL
    SELECT 'a.rahman@seed.unime.it', 'Transformer models','intermediate' UNION ALL
    SELECT 'a.rahman@seed.unime.it', 'Statistical analysis','advanced'   UNION ALL
    SELECT 'a.rahman@seed.unime.it', 'Linear algebra',   'advanced'     UNION ALL
    SELECT 'a.rahman@seed.unime.it', 'pandas',           'intermediate' UNION ALL
    SELECT 'a.rahman@seed.unime.it', 'Linux system administration', 'intermediate' UNION ALL

    -- Davide Esposito — generalist weak
    SELECT 'd.esposito@seed.unime.it', 'Python',     'beginner'     UNION ALL
    SELECT 'd.esposito@seed.unime.it', 'SQL',        'intermediate' UNION ALL
    SELECT 'd.esposito@seed.unime.it', 'HTML',       'intermediate' UNION ALL
    SELECT 'd.esposito@seed.unime.it', 'CSS',       'intermediate' UNION ALL
    SELECT 'd.esposito@seed.unime.it', 'Git',        'beginner'     UNION ALL

    -- Giorgia Palmieri — HCI
    SELECT 'g.palmieri@seed.unime.it', 'React',            'intermediate' UNION ALL
    SELECT 'g.palmieri@seed.unime.it', 'HTML',             'advanced'     UNION ALL
    SELECT 'g.palmieri@seed.unime.it', 'CSS',             'advanced'     UNION ALL
    SELECT 'g.palmieri@seed.unime.it', 'JavaScript',       'intermediate' UNION ALL
    SELECT 'g.palmieri@seed.unime.it', 'Web accessibility','advanced'     UNION ALL
    SELECT 'g.palmieri@seed.unime.it', 'Responsive web design', 'intermediate' UNION ALL
    SELECT 'g.palmieri@seed.unime.it', 'Git',              'intermediate' UNION ALL

    -- Nikolaos Papadopoulos — robotics/CV
    SELECT 'n.papadopoulos@seed.unime.it', 'C++',                    'advanced'     UNION ALL
    SELECT 'n.papadopoulos@seed.unime.it', 'Python',                 'intermediate' UNION ALL
    SELECT 'n.papadopoulos@seed.unime.it', 'Computer vision',        'advanced'     UNION ALL
    SELECT 'n.papadopoulos@seed.unime.it', 'PyTorch',                'intermediate' UNION ALL
    SELECT 'n.papadopoulos@seed.unime.it', 'Robotics programming',   'intermediate' UNION ALL
    SELECT 'n.papadopoulos@seed.unime.it', 'Linux system administration', 'advanced' UNION ALL
    SELECT 'n.papadopoulos@seed.unime.it', 'Git',                    'intermediate' UNION ALL

    -- Tommaso Moretti — backend/data eng
    SELECT 't.moretti@seed.unime.it', 'Python',              'advanced'     UNION ALL
    SELECT 't.moretti@seed.unime.it', 'SQL',                 'advanced'     UNION ALL
    SELECT 't.moretti@seed.unime.it', 'PostgreSQL',          'intermediate' UNION ALL
    SELECT 't.moretti@seed.unime.it', 'REST API development','intermediate' UNION ALL
    SELECT 't.moretti@seed.unime.it', 'Docker',              'intermediate' UNION ALL
    SELECT 't.moretti@seed.unime.it', 'ETL processes',       'intermediate' UNION ALL
    SELECT 't.moretti@seed.unime.it', 'Git',                 'intermediate' UNION ALL

    -- Beatrice Conte — applied ML/MLOps
    SELECT 'b.conte@seed.unime.it', 'Python',              'advanced'     UNION ALL
    SELECT 'b.conte@seed.unime.it', 'Machine learning',    'advanced'     UNION ALL
    SELECT 'b.conte@seed.unime.it', 'scikit-learn',        'advanced'     UNION ALL
    SELECT 'b.conte@seed.unime.it', 'MLOps',               'intermediate' UNION ALL
    SELECT 'b.conte@seed.unime.it', 'Docker',              'intermediate' UNION ALL
    SELECT 'b.conte@seed.unime.it', 'Statistical analysis','intermediate' UNION ALL
    SELECT 'b.conte@seed.unime.it', 'SQL',                 'intermediate' UNION ALL
    SELECT 'b.conte@seed.unime.it', 'Git',                 'intermediate' UNION ALL

    -- Yuxi Chen — algorithms/quant
    SELECT 'y.chen@seed.unime.it', 'C++',                   'advanced'     UNION ALL
    SELECT 'y.chen@seed.unime.it', 'Python',                'advanced'     UNION ALL
    SELECT 'y.chen@seed.unime.it', 'Algorithms',            'advanced'     UNION ALL
    SELECT 'y.chen@seed.unime.it', 'Data structures',       'advanced'     UNION ALL
    SELECT 'y.chen@seed.unime.it', 'Optimisation theory',   'intermediate' UNION ALL
    SELECT 'y.chen@seed.unime.it', 'Linear algebra',        'advanced'     UNION ALL
    SELECT 'y.chen@seed.unime.it', 'Probability theory',    'advanced'     UNION ALL
    SELECT 'y.chen@seed.unime.it', 'Git',                   'intermediate' UNION ALL

    SELECT 'l.ferraro@seed.unime.it', 'Java',                          'advanced' UNION ALL
    SELECT 'l.ferraro@seed.unime.it', 'Spring Framework',              'advanced' UNION ALL
    SELECT 'l.ferraro@seed.unime.it', 'PostgreSQL',                    'advanced' UNION ALL
    SELECT 'l.ferraro@seed.unime.it', 'SQL',                           'advanced' UNION ALL
    SELECT 'l.ferraro@seed.unime.it', 'REST API development',          'intermediate' UNION ALL
    SELECT 'l.ferraro@seed.unime.it', 'Apache Kafka',                  'intermediate' UNION ALL
    SELECT 'l.ferraro@seed.unime.it', 'Event-driven architecture',     'intermediate' UNION ALL
    SELECT 'l.ferraro@seed.unime.it', 'Integration testing',           'intermediate' UNION ALL
    SELECT 'm.rizzo@seed.unime.it', 'SQL',                           'advanced' UNION ALL
    SELECT 'm.rizzo@seed.unime.it', 'Python',                        'advanced' UNION ALL
    SELECT 'm.rizzo@seed.unime.it', 'Data analysis',                 'advanced' UNION ALL
    SELECT 'm.rizzo@seed.unime.it', 'ETL processes',                 'advanced' UNION ALL
    SELECT 'm.rizzo@seed.unime.it', 'Data visualisation',            'advanced' UNION ALL
    SELECT 'm.rizzo@seed.unime.it', 'pandas',                        'advanced' UNION ALL
    SELECT 'm.rizzo@seed.unime.it', 'Business intelligence',         'intermediate' UNION ALL
    SELECT 'm.rizzo@seed.unime.it', 'Query optimisation',            'intermediate' UNION ALL
    SELECT 'o.haddad@seed.unime.it', 'Computer networking',           'advanced' UNION ALL
    SELECT 'o.haddad@seed.unime.it', 'TCP/IP',                        'advanced' UNION ALL
    SELECT 'o.haddad@seed.unime.it', 'Linux system administration',   'advanced' UNION ALL
    SELECT 'o.haddad@seed.unime.it', 'Google Cloud Platform',         'intermediate' UNION ALL
    SELECT 'o.haddad@seed.unime.it', 'Terraform',                     'intermediate' UNION ALL
    SELECT 'o.haddad@seed.unime.it', 'Network security',              'intermediate' UNION ALL
    SELECT 'o.haddad@seed.unime.it', 'Bash / Shell scripting',        'advanced' UNION ALL
    SELECT 'o.haddad@seed.unime.it', 'Cloud architecture',            'beginner' UNION ALL
    SELECT 's.gallo@seed.unime.it', 'Software testing',              'advanced' UNION ALL
    SELECT 's.gallo@seed.unime.it', 'Quality assurance',             'advanced' UNION ALL
    SELECT 's.gallo@seed.unime.it', 'Unit testing',                  'advanced' UNION ALL
    SELECT 's.gallo@seed.unime.it', 'Integration testing',           'advanced' UNION ALL
    SELECT 's.gallo@seed.unime.it', 'Test-driven development',       'intermediate' UNION ALL
    SELECT 's.gallo@seed.unime.it', 'Python',                        'intermediate' UNION ALL
    SELECT 's.gallo@seed.unime.it', 'JavaScript',                    'intermediate' UNION ALL
    SELECT 's.gallo@seed.unime.it', 'GitHub Actions',                'intermediate' UNION ALL
    SELECT 'p.colombo@seed.unime.it', 'C',                             'advanced' UNION ALL
    SELECT 'p.colombo@seed.unime.it', 'Embedded systems',              'advanced' UNION ALL
    SELECT 'p.colombo@seed.unime.it', 'IoT',                           'advanced' UNION ALL
    SELECT 'p.colombo@seed.unime.it', 'Arduino',                       'advanced' UNION ALL
    SELECT 'p.colombo@seed.unime.it', 'Raspberry Pi',                  'advanced' UNION ALL
    SELECT 'p.colombo@seed.unime.it', 'C++',                           'intermediate' UNION ALL
    SELECT 'p.colombo@seed.unime.it', 'Real-time systems',             'intermediate' UNION ALL
    SELECT 'p.colombo@seed.unime.it', 'Rust',                          'beginner' UNION ALL
    SELECT 'a.popescu@seed.unime.it', 'React',                         'advanced' UNION ALL
    SELECT 'a.popescu@seed.unime.it', 'TypeScript',                    'advanced' UNION ALL
    SELECT 'a.popescu@seed.unime.it', 'JavaScript',                    'advanced' UNION ALL
    SELECT 'a.popescu@seed.unime.it', 'CSS',                           'advanced' UNION ALL
    SELECT 'a.popescu@seed.unime.it', 'HTML',                          'advanced' UNION ALL
    SELECT 'a.popescu@seed.unime.it', 'Web accessibility',             'advanced' UNION ALL
    SELECT 'a.popescu@seed.unime.it', 'Responsive web design',         'advanced' UNION ALL
    SELECT 'a.popescu@seed.unime.it', 'Tailwind CSS',                  'intermediate' UNION ALL
    SELECT 'j.park@seed.unime.it', 'Python',                        'advanced' UNION ALL
    SELECT 'j.park@seed.unime.it', 'Natural language processing',   'advanced' UNION ALL
    SELECT 'j.park@seed.unime.it', 'Machine learning',              'advanced' UNION ALL
    SELECT 'j.park@seed.unime.it', 'Transformer models',            'advanced' UNION ALL
    SELECT 'j.park@seed.unime.it', 'Deep learning',                 'intermediate' UNION ALL
    SELECT 'j.park@seed.unime.it', 'PyTorch',                       'intermediate' UNION ALL
    SELECT 'j.park@seed.unime.it', 'Data preprocessing',            'advanced' UNION ALL
    SELECT 'j.park@seed.unime.it', 'Model evaluation',              'intermediate' UNION ALL
    SELECT 'd.fontana@seed.unime.it', 'Robotics programming',          'advanced' UNION ALL
    SELECT 'd.fontana@seed.unime.it', 'C++',                           'advanced' UNION ALL
    SELECT 'd.fontana@seed.unime.it', 'Python',                        'intermediate' UNION ALL
    SELECT 'd.fontana@seed.unime.it', 'Real-time systems',             'intermediate' UNION ALL
    SELECT 'd.fontana@seed.unime.it', 'Linear algebra',                'intermediate' UNION ALL
    SELECT 'd.fontana@seed.unime.it', 'Embedded systems',              'intermediate' UNION ALL
    SELECT 'd.fontana@seed.unime.it', 'Computer vision',               'beginner' UNION ALL
    SELECT 'd.fontana@seed.unime.it', 'Linux system administration',   'intermediate' UNION ALL
    SELECT 'i.barbieri@seed.unime.it', 'Database design',               'advanced' UNION ALL
    SELECT 'i.barbieri@seed.unime.it', 'Query optimisation',            'advanced' UNION ALL
    SELECT 'i.barbieri@seed.unime.it', 'PostgreSQL',                    'advanced' UNION ALL
    SELECT 'i.barbieri@seed.unime.it', 'MySQL',                         'advanced' UNION ALL
    SELECT 'i.barbieri@seed.unime.it', 'SQL',                           'advanced' UNION ALL
    SELECT 'i.barbieri@seed.unime.it', 'Go',                            'intermediate' UNION ALL
    SELECT 'i.barbieri@seed.unime.it', 'Data structures',               'advanced' UNION ALL
    SELECT 'i.barbieri@seed.unime.it', 'Data modelling',                'intermediate' UNION ALL
    SELECT 'n.caruso@seed.unime.it', 'Digital forensics',             'advanced' UNION ALL
    SELECT 'n.caruso@seed.unime.it', 'Incident response',             'advanced' UNION ALL
    SELECT 'n.caruso@seed.unime.it', 'Malware analysis',              'intermediate' UNION ALL
    SELECT 'n.caruso@seed.unime.it', 'Cybersecurity',                 'advanced' UNION ALL
    SELECT 'n.caruso@seed.unime.it', 'Linux system administration',   'intermediate' UNION ALL
    SELECT 'n.caruso@seed.unime.it', 'Python',                        'intermediate' UNION ALL
    SELECT 'n.caruso@seed.unime.it', 'Technical writing',             'advanced' UNION ALL
    SELECT 'n.caruso@seed.unime.it', 'Security auditing',             'intermediate' UNION ALL
    SELECT 'c.serra@seed.unime.it', 'Python',                        'advanced' UNION ALL
    SELECT 'c.serra@seed.unime.it', 'SQL',                           'advanced' UNION ALL
    SELECT 'c.serra@seed.unime.it', 'Data analysis',                 'advanced' UNION ALL
    SELECT 'c.serra@seed.unime.it', 'Database design',               'intermediate' UNION ALL
    SELECT 'c.serra@seed.unime.it', 'Requirements analysis',         'advanced' UNION ALL
    SELECT 'c.serra@seed.unime.it', 'Stakeholder management',        'intermediate' UNION ALL
    SELECT 'c.serra@seed.unime.it', 'Statistical analysis',          'intermediate' UNION ALL
    SELECT 'c.serra@seed.unime.it', 'Identity and access management', 'beginner' UNION ALL
    SELECT 'a.vitale@seed.unime.it', 'Monitoring and logging',        'advanced' UNION ALL
    SELECT 'a.vitale@seed.unime.it', 'Prometheus',                    'advanced' UNION ALL
    SELECT 'a.vitale@seed.unime.it', 'Grafana',                       'advanced' UNION ALL
    SELECT 'a.vitale@seed.unime.it', 'Docker',                        'intermediate' UNION ALL
    SELECT 'a.vitale@seed.unime.it', 'Linux system administration',   'advanced' UNION ALL
    SELECT 'a.vitale@seed.unime.it', 'Incident response',             'intermediate' UNION ALL
    SELECT 'a.vitale@seed.unime.it', 'Bash / Shell scripting',        'intermediate' UNION ALL
    SELECT 'a.vitale@seed.unime.it', 'Nginx',                         'intermediate'
) x ON u.email = x.em
JOIN skills sk ON sk.name = x.sname;


-- ============================================================================
-- INTERNSHIP OFFERS (20)
-- type='company' for corporate postings, 'research' for professor postings
-- ============================================================================

INSERT INTO internship_offers
    (posted_by_user_id, type, title, description, domain, capacity, filled, min_cfu,
     required_program, duration_months, location, is_remote, status,
     application_deadline, start_date, is_paid, stipend_monthly, contact_email)
VALUES

((SELECT id FROM users WHERE email='careers@reply.seed.company'), 'company',
 'AI/ML Engineer Intern — Reply AI Lab',
 'Join Reply''s AI research and innovation practice in Milan. You will work alongside senior ML engineers on production applications of large language models: retrieval-augmented generation systems for enterprise knowledge bases, fine-tuning pipelines for domain-specific tasks, and evaluation frameworks for LLM outputs. Typical tech stack: Python, PyTorch, HuggingFace, LangChain, AWS SageMaker. You will pair with a mentor for the first month, then own a scoped feature within a client project. Prior exposure to transformers and modern NLP is important; industrial ML experience is not required.',
 'Artificial Intelligence', 2, 0, 130, 'Informatica (L-31)', 6, 'Milano', 0, 'open',
 '2026-03-15', '2026-04-01', 1, 900.00, 'careers@reply.seed.company'),

((SELECT id FROM users WHERE email='careers@reply.seed.company'), 'company',
 'Cloud Native Engineer Intern — Storm Reply',
 'Storm Reply is our AWS Premier Partner practice. Interns join engineering squads building cloud-native platforms for finance and telco clients — event-driven architectures with EKS, Terraform, and step functions. You will contribute to real client codebases (with mentorship and paired reviews), write infrastructure-as-code modules, and participate in on-call shadowing after month two. Interest in reliability engineering is welcomed.',
 'Cloud Computing', 1, 0, 130, NULL, 6, 'Torino', 0, 'open',
 '2026-03-15', '2026-04-01', 1, 850.00, 'careers@reply.seed.company'),

((SELECT id FROM users WHERE email='careers@reply.seed.company'), 'company',
 'Cybersecurity Analyst Intern — Communication Valley Reply',
 'Communication Valley Reply is Reply''s cybersecurity practice, running one of Italy''s largest 24/7 SOCs. Interns rotate across three tracks over six months: SOC monitoring (detection engineering with Splunk and Sentinel), vulnerability management (Tenable, custom Python scripts), and DevSecOps (SAST/DAST pipelines with SonarQube, Semgrep, and OWASP ZAP). You will work on real client alerts under supervision. Strong Linux fundamentals expected.',
 'Cybersecurity', 1, 0, 135, NULL, 6, 'Milano', 0, 'open',
 '2026-03-15', '2026-04-01', 1, 950.00, 'careers@reply.seed.company'),

((SELECT id FROM users WHERE email='talent@engineering.seed.company'), 'company',
 'Full-Stack Developer Intern — Public Sector Practice',
 'Engineering''s public sector division builds citizen-facing digital services for Italian regional and national agencies. This internship focuses on frontend development in React and TypeScript against a Java Spring Boot backend for a modernization program serving 2M+ citizens annually. You will work on a real feature end-to-end: from ticket refinement through implementation, code review, and acceptance testing. Emphasis on accessibility (WCAG 2.1 AA compliance is mandatory for public services in Italy).',
 'Web Development', 3, 0, 120, NULL, 6, 'Roma', 0, 'open',
 '2026-03-20', '2026-04-15', 1, 800.00, 'talent@engineering.seed.company'),

((SELECT id FROM users WHERE email='talent@engineering.seed.company'), 'company',
 'Data Engineer Intern — Healthcare Analytics',
 'The healthcare informatics division processes clinical and administrative data for regional health authorities. Interns join an existing data platform team working with Spark, Airflow, and Databricks on data pipelines that feed reporting and analytics products. You will implement and test one end-to-end pipeline (source → transformation → mart) over the placement. Interest in data quality and reproducibility is more important than prior big-data experience.',
 'Data Science', 1, 0, 130, NULL, 6, 'Bologna', 1, 'open',
 '2026-03-20', '2026-04-15', 1, 850.00, 'talent@engineering.seed.company'),

((SELECT id FROM users WHERE email='recruiting@nttdata.seed.company'), 'company',
 'Java Backend Engineer Intern — Financial Services',
 'Join a delivery team building high-throughput backend services for a top-three Italian bank. Tech: Java 21, Spring Boot 3, Kafka, PostgreSQL, running on OpenShift. The internship pairs you with a senior engineer for the full six months. You will own small production features (behind feature flags), participate in incident post-mortems, and receive structured mentoring in software design, testing, and observability practices.',
 'Software Engineering', 2, 0, 135, NULL, 6, 'Milano', 0, 'open',
 '2026-03-25', '2026-04-15', 1, 900.00, 'recruiting@nttdata.seed.company'),

((SELECT id FROM users WHERE email='recruiting@nttdata.seed.company'), 'company',
 'Data Science Intern — Advanced Analytics',
 'NTT Data''s advanced analytics practice serves finance, retail and telecommunications clients. Interns are embedded in one client engagement for the placement — typical work spans exploratory data analysis, feature engineering, model development (mostly classical ML: gradient boosting, time-series methods), and translating results for non-technical stakeholders. Strong statistics foundation expected; MLOps exposure is a plus but not required.',
 'Data Science', 1, 0, 140, NULL, 6, 'Milano', 1, 'open',
 '2026-03-25', '2026-04-15', 1, 900.00, 'recruiting@nttdata.seed.company'),

((SELECT id FROM users WHERE email='jobs@sicilytechhub.seed.company'), 'company',
 'Mobile Developer Intern — Tourism App',
 'Portfolio startup building a native mobile app for cultural tourism in Sicily (guided walking tours with AR overlays, offline maps, audio guides in 5 languages). The intern will own one significant module — likely the offline map cache layer or the audio playback subsystem — end-to-end in Kotlin (Android). iOS parity handled by a contractor. Small team, direct product ownership.',
 'Mobile Development', 1, 0, 120, NULL, 6, 'Catania', 0, 'open',
 '2026-04-01', '2026-05-01', 1, 700.00, 'jobs@sicilytechhub.seed.company'),

((SELECT id FROM users WHERE email='people@bendingspoons.seed.company'), 'company',
 'Software Engineer Intern — Consumer Apps',
 'Bending Spoons hires extremely selectively; we expect the top few percent of the technical population. Interns join a product team owning a consumer app used by tens of millions and immediately contribute to production code. Six-month structured mentorship, weekly 1:1s, monthly technical rotations. You should be comfortable with algorithms and data structures at competitive-programming level, and be able to reason precisely about tradeoffs.',
 'Software Engineering', 2, 0, 145, NULL, 6, 'Milano', 0, 'open',
 '2026-02-28', '2026-04-01', 1, 1400.00, 'people@bendingspoons.seed.company'),

((SELECT id FROM users WHERE email='careers@almaviva.seed.company'), 'company',
 'DevOps Engineer Intern — Transport Systems',
 'Almaviva runs mission-critical systems for Trenitalia and Italian railway infrastructure. This DevOps internship sits within the platform team maintaining the CI/CD infrastructure (Jenkins, GitLab CI, ArgoCD) for hundreds of microservices. Interns build tooling — pipeline linters, deployment dashboards, security scan integrations — that the rest of engineering uses daily. Strong Linux and shell scripting expected.',
 'DevOps', 1, 0, 130, NULL, 6, 'Roma', 0, 'open',
 '2026-03-30', '2026-04-30', 1, 800.00, 'careers@almaviva.seed.company'),

((SELECT id FROM users WHERE email='careers@musixmatch.seed.company'), 'company',
 'NLP Engineer Intern — Language ID and Translation',
 'Musixmatch operates one of the largest music lyrics datasets in the world, in 80+ languages. The NLP team owns the language identification pipeline (used for auto-tagging incoming submissions) and the translation-alignment stack (used to sync translated lyrics to audio timestamps). Interns pick one improvement: benchmarking newer LID models against production, improving alignment for low-resource languages, or experimenting with LLM-assisted translation quality scoring.',
 'Artificial Intelligence', 1, 0, 140, NULL, 6, 'Bologna', 1, 'open',
 '2026-03-10', '2026-04-15', 1, 1100.00, 'careers@musixmatch.seed.company'),

((SELECT id FROM users WHERE email='distefano@seed.unime.it'), 'research',
 'Research Internship — DevSecOps Pipeline Evaluation',
 'A university-hosted research internship as part of an ongoing project on static application security testing (SAST) evaluation. The intern will help build a reproducible benchmark harness comparing CodeQL, Semgrep, and SonarQube on a corpus of deliberately vulnerable applications (PyGoat, WebGoat, Juliet Test Suite subset). Deliverables include the harness, an evaluation report, and possibly co-authorship on a workshop paper. Suited to a student considering a thesis in this area.',
 'Cybersecurity', 1, 0, 130, NULL, 6, 'Messina', 0, 'open',
 '2026-03-31', '2026-04-15', 0, NULL, 'distefano@seed.unime.it'),

((SELECT id FROM users WHERE email='manco@seed.unime.it'), 'research',
 'Research Internship — NLP for Historical Documents',
 'Research internship on a project applying transformer-based NLP to a corpus of digitised historical Sicilian administrative documents (16th-18th century). The intern will work on named-entity recognition and coreference resolution on this challenging low-resource domain. Some familiarity with modern NLP is required.',
 'Artificial Intelligence', 1, 0, 130, NULL, 6, 'Messina', 0, 'open',
 '2026-03-31', '2026-04-15', 0, NULL, 'manco@seed.unime.it'),

((SELECT id FROM users WHERE email='longo@seed.unime.it'), 'research',
 'Research Internship — Interpretable ML for Clinical Decision Support',
 'Applied ML research on a dataset of anonymised electronic health records provided by a partner hospital. The intern will work on interpretable models (rule-based ensembles, calibrated logistic regression, SHAP explanations) for a specific clinical use case to be scoped on start. Strong statistical foundations are more important than deep-learning expertise.',
 'Data Science', 1, 0, 135, NULL, 6, 'Messina', 0, 'open',
 '2026-03-31', '2026-04-15', 0, NULL, 'longo@seed.unime.it'),

((SELECT id FROM users WHERE email='villari@seed.unime.it'), 'research',
 'Research Internship — Edge-to-Cloud IoT Data Flows',
 'Research on secure, low-latency data-flow architectures spanning edge sensors to cloud analytics platforms. The intern joins an ongoing European project and contributes to the middleware layer (Python and Go), plus benchmarks under simulated network conditions. Interest in both systems and security angles is helpful.',
 'Cloud Computing', 1, 0, 130, NULL, 6, 'Messina', 1, 'open',
 '2026-03-31', '2026-04-15', 0, NULL, 'villari@seed.unime.it');


-- ============================================================================
-- OFFER SKILLS — requirements per offer (importance + minimum_proficiency)
-- ============================================================================


INSERT INTO offer_skills (offer_id, skill_id, importance, minimum_proficiency)
SELECT o.id, sk.id, x.importance, x.min_prof
FROM internship_offers o
JOIN (
    -- Reply AI/ML
    SELECT 'AI/ML Engineer Intern — Reply AI Lab' AS otitle, 'Python' AS sname, 'required'  AS importance, 'advanced'     AS min_prof UNION ALL
    SELECT 'AI/ML Engineer Intern — Reply AI Lab', 'Machine learning',    'required',  'advanced'     UNION ALL
    SELECT 'AI/ML Engineer Intern — Reply AI Lab', 'PyTorch',             'required',  'intermediate' UNION ALL
    SELECT 'AI/ML Engineer Intern — Reply AI Lab', 'Deep learning',       'required',  'intermediate' UNION ALL
    SELECT 'AI/ML Engineer Intern — Reply AI Lab', 'Transformer models',  'preferred', 'intermediate' UNION ALL
    SELECT 'AI/ML Engineer Intern — Reply AI Lab', 'AWS',                 'preferred', 'beginner'     UNION ALL

    -- Reply Cloud
    SELECT 'Cloud Native Engineer Intern — Storm Reply', 'AWS',                          'required',  'intermediate' UNION ALL
    SELECT 'Cloud Native Engineer Intern — Storm Reply', 'Docker',                       'required',  'intermediate' UNION ALL
    SELECT 'Cloud Native Engineer Intern — Storm Reply', 'Kubernetes',                   'required',  'beginner'     UNION ALL
    SELECT 'Cloud Native Engineer Intern — Storm Reply', 'Terraform',                    'required',  'beginner'     UNION ALL
    SELECT 'Cloud Native Engineer Intern — Storm Reply', 'Linux system administration',  'required',  'intermediate' UNION ALL
    SELECT 'Cloud Native Engineer Intern — Storm Reply', 'Python',                       'preferred', 'intermediate' UNION ALL

    -- Reply Cybersec
    SELECT 'Cybersecurity Analyst Intern — Communication Valley Reply', 'Linux system administration',   'required',  'advanced'     UNION ALL
    SELECT 'Cybersecurity Analyst Intern — Communication Valley Reply', 'Network security',              'required',  'advanced'     UNION ALL
    SELECT 'Cybersecurity Analyst Intern — Communication Valley Reply', 'Penetration testing',           'required',  'intermediate' UNION ALL
    SELECT 'Cybersecurity Analyst Intern — Communication Valley Reply', 'DevSecOps',                     'required',  'intermediate' UNION ALL
    SELECT 'Cybersecurity Analyst Intern — Communication Valley Reply', 'SAST / static security testing','preferred', 'intermediate' UNION ALL
    SELECT 'Cybersecurity Analyst Intern — Communication Valley Reply', 'Python',                        'preferred', 'intermediate' UNION ALL

    -- Engineering Full-Stack
    SELECT 'Full-Stack Developer Intern — Public Sector Practice', 'React',       'required',  'intermediate' UNION ALL
    SELECT 'Full-Stack Developer Intern — Public Sector Practice', 'TypeScript',  'required',  'intermediate' UNION ALL
    SELECT 'Full-Stack Developer Intern — Public Sector Practice', 'Java',        'required',  'intermediate' UNION ALL
    SELECT 'Full-Stack Developer Intern — Public Sector Practice', 'Spring Framework','required','beginner'   UNION ALL
    SELECT 'Full-Stack Developer Intern — Public Sector Practice', 'HTML',        'required',  'intermediate' UNION ALL
    SELECT 'Full-Stack Developer Intern — Public Sector Practice', 'CSS',        'required',  'intermediate' UNION ALL
    SELECT 'Full-Stack Developer Intern — Public Sector Practice', 'Web accessibility','preferred','beginner' UNION ALL

    -- Engineering Data Eng
    SELECT 'Data Engineer Intern — Healthcare Analytics', 'Python',              'required',  'intermediate' UNION ALL
    SELECT 'Data Engineer Intern — Healthcare Analytics', 'SQL',                 'required',  'intermediate' UNION ALL
    SELECT 'Data Engineer Intern — Healthcare Analytics', 'ETL processes',       'preferred', 'beginner'     UNION ALL
    SELECT 'Data Engineer Intern — Healthcare Analytics', 'Statistical analysis','preferred', 'beginner'     UNION ALL

    -- NTT Java
    SELECT 'Java Backend Engineer Intern — Financial Services', 'Java',              'required',  'advanced'     UNION ALL
    SELECT 'Java Backend Engineer Intern — Financial Services', 'Spring Framework',  'required',  'intermediate' UNION ALL
    SELECT 'Java Backend Engineer Intern — Financial Services', 'SQL',               'required',  'intermediate' UNION ALL
    SELECT 'Java Backend Engineer Intern — Financial Services', 'REST API development','required','intermediate' UNION ALL
    SELECT 'Java Backend Engineer Intern — Financial Services', 'PostgreSQL',        'preferred', 'beginner'     UNION ALL
    SELECT 'Java Backend Engineer Intern — Financial Services', 'Docker',            'preferred', 'beginner'     UNION ALL

    -- NTT Data Science
    SELECT 'Data Science Intern — Advanced Analytics', 'Python',              'required',  'advanced'     UNION ALL
    SELECT 'Data Science Intern — Advanced Analytics', 'Statistical analysis','required',  'advanced'     UNION ALL
    SELECT 'Data Science Intern — Advanced Analytics', 'Machine learning',    'required',  'intermediate' UNION ALL
    SELECT 'Data Science Intern — Advanced Analytics', 'SQL',                 'required',  'intermediate' UNION ALL
    SELECT 'Data Science Intern — Advanced Analytics', 'R',                   'preferred', 'intermediate' UNION ALL

    -- Sicily AgriTech

    -- Sicily Mobile
    SELECT 'Mobile Developer Intern — Tourism App', 'Kotlin',              'required',  'intermediate' UNION ALL
    SELECT 'Mobile Developer Intern — Tourism App', 'Android development', 'required',  'intermediate' UNION ALL
    SELECT 'Mobile Developer Intern — Tourism App', 'Git',                 'preferred', 'intermediate' UNION ALL

    -- Bending Spoons SWE
    SELECT 'Software Engineer Intern — Consumer Apps', 'Data structures',           'required',  'advanced'     UNION ALL
    SELECT 'Software Engineer Intern — Consumer Apps', 'Algorithms',                'required',  'advanced'     UNION ALL
    SELECT 'Software Engineer Intern — Consumer Apps', 'Object-oriented programming','required', 'intermediate' UNION ALL
    SELECT 'Software Engineer Intern — Consumer Apps', 'Python',                    'preferred', 'intermediate' UNION ALL
    SELECT 'Software Engineer Intern — Consumer Apps', 'C++',                       'preferred', 'intermediate' UNION ALL
    SELECT 'Software Engineer Intern — Consumer Apps', 'Git',                       'required',  'intermediate' UNION ALL

    -- Bending Spoons ML

    -- Almaviva DevOps
    SELECT 'DevOps Engineer Intern — Transport Systems', 'Linux system administration', 'required',  'advanced'     UNION ALL
    SELECT 'DevOps Engineer Intern — Transport Systems', 'Bash / Shell scripting',      'required',  'intermediate' UNION ALL
    SELECT 'DevOps Engineer Intern — Transport Systems', 'Docker',                      'required',  'intermediate' UNION ALL
    SELECT 'DevOps Engineer Intern — Transport Systems', 'CI/CD pipelines',             'required',  'beginner'     UNION ALL
    SELECT 'DevOps Engineer Intern — Transport Systems', 'GitHub Actions',              'preferred', 'beginner'     UNION ALL
    SELECT 'DevOps Engineer Intern — Transport Systems', 'Python',                      'preferred', 'beginner'     UNION ALL

    -- Almaviva Java/Angular

    -- UniCredit Cybersec

    -- Musixmatch NLP
    SELECT 'NLP Engineer Intern — Language ID and Translation', 'Python',           'required',  'advanced'     UNION ALL
    SELECT 'NLP Engineer Intern — Language ID and Translation', 'Machine learning', 'required',  'intermediate' UNION ALL
    SELECT 'NLP Engineer Intern — Language ID and Translation', 'Natural language processing','required','intermediate' UNION ALL
    SELECT 'NLP Engineer Intern — Language ID and Translation', 'Deep learning',    'preferred', 'intermediate' UNION ALL
    SELECT 'NLP Engineer Intern — Language ID and Translation', 'PyTorch',          'preferred', 'intermediate' UNION ALL

    -- Musixmatch Backend

    -- Distefano DevSecOps
    SELECT 'Research Internship — DevSecOps Pipeline Evaluation', 'Python',    'required',  'intermediate' UNION ALL
    SELECT 'Research Internship — DevSecOps Pipeline Evaluation', 'Linux system administration','required','intermediate' UNION ALL
    SELECT 'Research Internship — DevSecOps Pipeline Evaluation', 'DevSecOps', 'required',  'beginner'     UNION ALL
    SELECT 'Research Internship — DevSecOps Pipeline Evaluation', 'SAST / static security testing','required','beginner' UNION ALL
    SELECT 'Research Internship — DevSecOps Pipeline Evaluation', 'Git',       'required',  'intermediate' UNION ALL

    -- Manco NLP
    SELECT 'Research Internship — NLP for Historical Documents', 'Python',           'required',  'advanced'     UNION ALL
    SELECT 'Research Internship — NLP for Historical Documents', 'Machine learning', 'required',  'intermediate' UNION ALL
    SELECT 'Research Internship — NLP for Historical Documents', 'Natural language processing','required','intermediate' UNION ALL
    SELECT 'Research Internship — NLP for Historical Documents', 'Deep learning',    'preferred', 'intermediate' UNION ALL

    -- Longo ML Clinical
    SELECT 'Research Internship — Interpretable ML for Clinical Decision Support', 'Python',              'required',  'advanced'     UNION ALL
    SELECT 'Research Internship — Interpretable ML for Clinical Decision Support', 'Statistical analysis','required',  'advanced'     UNION ALL
    SELECT 'Research Internship — Interpretable ML for Clinical Decision Support', 'Machine learning',    'required',  'intermediate' UNION ALL
    SELECT 'Research Internship — Interpretable ML for Clinical Decision Support', 'scikit-learn',        'preferred', 'intermediate' UNION ALL
    SELECT 'Research Internship — Interpretable ML for Clinical Decision Support', 'R',                   'preferred', 'intermediate' UNION ALL

    -- Villari IoT
    SELECT 'Research Internship — Edge-to-Cloud IoT Data Flows', 'Python', 'required',  'intermediate' UNION ALL
    SELECT 'Research Internship — Edge-to-Cloud IoT Data Flows', 'Go',     'preferred', 'beginner'     UNION ALL
    SELECT 'Research Internship — Edge-to-Cloud IoT Data Flows', 'Linux system administration','required','intermediate' UNION ALL
    SELECT 'Research Internship — Edge-to-Cloud IoT Data Flows', 'IoT',    'required',  'beginner'
) x ON o.title = x.otitle
JOIN skills sk ON sk.name = x.sname;


-- ============================================================================
-- Verification — run these after seeding to confirm counts
-- ============================================================================
-- SELECT COUNT(*) FROM users        WHERE email LIKE '%@seed.%';                     -- expect 43
-- SELECT COUNT(*) FROM students     WHERE user_id IN (SELECT id FROM users WHERE email LIKE '%@seed.unime.it');  -- 30
-- SELECT COUNT(*) FROM professors   WHERE user_id IN (SELECT id FROM users WHERE email LIKE '%@seed.unime.it');  -- 5
-- SELECT COUNT(*) FROM companies    WHERE user_id IN (SELECT id FROM users WHERE email LIKE '%@seed.company');   -- 8
-- SELECT COUNT(*) FROM internship_offers WHERE contact_email LIKE '%@seed.%';        -- 15
-- SELECT SUM(capacity) FROM internship_offers WHERE status = 'open';                 -- 20 seats
-- SELECT COUNT(*) FROM applications;                                                 -- 0, by design
-- SELECT COUNT(*) FROM student_preferences;                                          -- 0, by design
-- SELECT COUNT(*) FROM offer_rankings;                                               -- 0, by design