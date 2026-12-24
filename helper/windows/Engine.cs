using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Text;
using System.Threading;

/// <summary>
/// Runs the helper without a window and starts it again when it fails.
/// `helper/src/host.ts` describes what they say to each other.
/// </summary>
class Engine
{
    /// <summary>What the helper answers when another copy is at work.</summary>
    const int AlreadyRunning = 3;

    public event Action<Dictionary<string, object>> Received;

    /// <summary>It ended by itself. True when another copy is at work.</summary>
    public event Action<bool> Failed;

    readonly Installation installation;
    readonly SynchronizationContext ui;
    readonly System.Windows.Forms.Timer restart = new System.Windows.Forms.Timer();
    Process process;
    DateTime startedAt;
    int seconds = 2;
    bool isStopping;

    public Engine(Installation installation, SynchronizationContext ui)
    {
        this.installation = installation;
        this.ui = ui;
        restart.Tick += delegate
        {
            restart.Stop();
            Start();
        };
    }

    public void Start()
    {
        ProcessStartInfo start = installation.Helper("serve");
        start.CreateNoWindow = true;
        start.RedirectStandardInput = true;
        start.RedirectStandardOutput = true;
        start.RedirectStandardError = true;
        start.StandardOutputEncoding = new UTF8Encoding(false);

        Process next = new Process { StartInfo = start, EnableRaisingEvents = true };
        next.OutputDataReceived += (sender, e) => Post(next, delegate
        {
            if (!string.IsNullOrEmpty(e.Data) && Received != null)
            {
                Received(Json.Parse(e.Data));
            }
        });
        // Read, so that it never fills up, and dropped: it could quote a task.
        next.ErrorDataReceived += delegate { };
        next.Exited += delegate { Post(next, Ended); };

        startedAt = DateTime.UtcNow;
        process = next;

        try
        {
            next.Start();
        }
        catch (System.ComponentModel.Win32Exception)
        {
            process = null;
            Retry(false);

            return;
        }

        next.BeginOutputReadLine();
        next.BeginErrorReadLine();
    }

    public void Send(object command)
    {
        if (process == null)
        {
            return;
        }

        try
        {
            byte[] line = Encoding.UTF8.GetBytes(Json.Write(command) + "\n");
            process.StandardInput.BaseStream.Write(line, 0, line.Length);
            process.StandardInput.BaseStream.Flush();
        }
        catch (System.IO.IOException)
        {
            // It is ending. `Ended` starts it again.
        }
    }

    /// <summary>Let it give its task back, and end it if it takes too long.</summary>
    public void Stop(TimeSpan patience)
    {
        isStopping = true;
        restart.Stop();
        Process last = process;

        if (last == null)
        {
            return;
        }

        Send(new { command = "stop" });
        process = null;

        if (!last.WaitForExit((int)patience.TotalMilliseconds))
        {
            ProcessStartInfo kill = new ProcessStartInfo
            {
                FileName = System.IO.Path.Combine(Environment.SystemDirectory, "taskkill.exe"),
                Arguments = "/pid " + last.Id + " /t /f",
                CreateNoWindow = true,
                UseShellExecute = false,
            };

            // With what it started, such as the AI.
            using (Process killing = Process.Start(kill))
            {
                killing.WaitForExit(5000);
            }
        }
    }

    void Ended()
    {
        int code = process.ExitCode;
        process = null;
        Retry(code == AlreadyRunning);
    }

    /// <summary>Soon at first, and less often while it keeps failing.</summary>
    void Retry(bool isAlreadyRunning)
    {
        if (isStopping)
        {
            return;
        }

        if (DateTime.UtcNow - startedAt > TimeSpan.FromMinutes(5))
        {
            seconds = 2;
        }

        restart.Interval = (isAlreadyRunning ? 15 : seconds) * 1000;
        restart.Start();
        seconds = Math.Min(seconds * 2, 300);

        if (Failed != null)
        {
            Failed(isAlreadyRunning);
        }
    }

    /// <summary>On the thread of the window, and only about the current process.</summary>
    void Post(Process about, Action action)
    {
        ui.Post(delegate
        {
            if (process == about)
            {
                action();
            }
        }, null);
    }
}
