# The stand console (TDD-008). Stand only.
FROM python:3.13-alpine
WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir --require-hashes --no-deps -r requirements.txt
COPY stand_console ./stand_console
COPY tests ./tests
# The Docker socket is root-owned; the console reads it, so it runs as root inside its own container (TDD-008 §4.5).
EXPOSE 8095
CMD ["python3", "-u", "-m", "stand_console"]
